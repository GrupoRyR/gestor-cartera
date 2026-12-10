<?php

namespace App\Modules\Soportes\Application\Upload;

use App\Models\User;
use App\Modules\Core\Contracts\AuditLogger;
use App\Modules\Core\Contracts\CarteraRepository;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Data\ClientDetail;
use App\Modules\Core\Contracts\Data\ClientSummary;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Modules\Soportes\Domain\Exceptions\ReceiptRefused;
use App\Modules\Soportes\Domain\ReceiptStatus;
use App\Modules\Soportes\Infrastructure\Files\ReceiptStorage;
use App\Modules\Soportes\Infrastructure\Models\Receipt;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Uploads a payment receipt: a pending receipt of one client covering one
 * or more of its open invoices, overdue or not, with its files.
 *
 * It runs as the authenticated user, because the portfolio scope comes from
 * them: CarteraRepository::client() must find the client (an advisor only
 * finds their own clients; the portfolio team, any client of the companies
 * in scope) and every document number must be one of its open invoices.
 * The client and invoice fields are copied, so the receipt never depends on
 * a later snapshot. The app never marks an invoice as paid and sends no
 * e-mail.
 *
 * The files are written first; when the database work fails they are
 * deleted again, so no file is left without its receipt.
 *
 * A receipt that may duplicate another is marked, never refused
 * (possible_duplicate_of): see possibleDuplicateOf().
 */
final readonly class UploadReceipt
{
    public function __construct(
        private CarteraRepository $cartera,
        private OpenInvoices $open,
        private ReceiptStorage $storage,
        private AuditLogger $audit,
        private CurrentCompany $current,
    ) {}

    /**
     * @throws ReceiptRefused When the client is out of scope or of a company without payment
     *                        supports (SDC), a document is not an open invoice of the client,
     *                        or a file is not really a PDF, JPG or PNG.
     */
    public function handle(NewReceipt $input, User $uploader): Receipt
    {
        $client = $this->cartera->client($input->clientId);

        if ($client === null || ! $this->current->of($client->summary->company)->has(CompanyFeature::Soportes)) {
            throw ReceiptRefused::clientNotFound($input->clientId);
        }

        $invoices = $this->invoices($input);

        foreach ($input->files as $file) {
            $this->storage->acceptedType($file);
        }

        $paths = [];

        try {
            $files = [];

            foreach ($input->files as $file) {
                $paths[] = $path = $this->storage->store($file, $client->summary->company, CarbonImmutable::now());
                $files[] = [
                    'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime' => $this->storage->acceptedType($file),
                    'size' => (int) $file->getSize(),
                    'sha256' => hash_file('sha256', $file->getPathname()) ?: throw new RuntimeException('The receipt file could not be hashed.'),
                ];
            }

            return DB::transaction(fn (): Receipt => $this->save($input, $client, $invoices, $files, $uploader));
        } catch (Throwable $e) {
            $this->storage->delete($paths);

            throw $e;
        }
    }

    /**
     * The open invoices of the selected documents, every installment of
     * each one.
     *
     * @return list<Invoice>
     *
     * @throws ReceiptRefused When a document is not an open invoice of the client.
     */
    private function invoices(NewReceipt $input): array
    {
        $documents = [];

        foreach ($this->open->byDocument($input->clientId) as $installments) {
            $documents[$installments[0]->documentNumber] = $installments;
        }

        $missing = array_values(array_filter(
            array_unique($input->documentNumbers),
            fn (string $number): bool => ! isset($documents[$number]),
        ));

        if ($missing !== []) {
            throw ReceiptRefused::invoicesNotOpen($input->clientId, $missing);
        }

        $invoices = [];

        foreach (array_unique($input->documentNumbers) as $number) {
            $invoices = [...$invoices, ...$documents[$number]];
        }

        return $invoices;
    }

    /**
     * @param  list<Invoice>  $invoices
     * @param  list<array{path: string, original_name: string, mime: string, size: int, sha256: string}>  $files
     */
    private function save(NewReceipt $input, ClientDetail $client, array $invoices, array $files, User $uploader): Receipt
    {
        $summary = $client->summary;

        $receipt = Receipt::query()->create([
            'company' => $summary->company,
            'client_id' => $summary->id,
            'client_code' => $summary->code,
            'client_name' => $summary->name,
            'advisor_code' => $summary->advisor?->code,
            'amount' => $input->amount,
            'paid_at' => $input->paidAt->format('Y-m-d'),
            'method' => $input->method,
            'note' => $input->note,
            'status' => ReceiptStatus::Pending,
            'possible_duplicate_of' => $this->possibleDuplicateOf($input, $summary, array_column($files, 'sha256')),
            'uploaded_by' => $uploader->getKey(),
        ]);

        foreach ($invoices as $invoice) {
            $receipt->invoices()->create([
                'document_number' => $invoice->documentNumber,
                'document_type' => $invoice->documentType,
                'due_at' => $invoice->dueAt->format('Y-m-d'),
                'balance' => number_format($invoice->balance, 2, '.', ''),
                'days_overdue' => $invoice->daysOverdue,
            ]);
        }

        $receipt->files()->createMany($files);

        $this->audit->record('soportes.receipt.uploaded', 'soporte', $receipt->id, [
            'company' => $summary->company->value,
            'client_id' => $summary->id,
            'amount' => $receipt->amount,
            'paid_at' => $input->paidAt->format('Y-m-d'),
            'method' => $input->method?->value,
            'status' => ReceiptStatus::Pending->value,
            'possible_duplicate_of' => $receipt->possible_duplicate_of,
        ], [
            'invoices' => count(array_unique($input->documentNumbers)),
            'files' => count($files),
        ]);

        return $receipt;
    }

    /**
     * The earliest receipt of the same company, not rejected, that has one
     * of these files, or the same client, amount and payment date. Files
     * uploaded before their hash was kept never match by file.
     *
     * @param  list<string>  $hashes
     */
    private function possibleDuplicateOf(NewReceipt $input, ClientSummary $client, array $hashes): ?int
    {
        $id = Receipt::query()
            ->where('company', $client->company->value)
            ->where('status', '!=', ReceiptStatus::Rejected->value)
            ->where(fn (Builder $match) => $match
                ->whereHas('files', fn (Builder $files) => $files->whereIn('sha256', $hashes))
                ->orWhere(fn (Builder $same) => $same
                    ->where('client_id', $client->id)
                    ->where('amount', $input->amount)
                    ->whereDate('paid_at', $input->paidAt->format('Y-m-d'))))
            ->min('id');

        return $id === null ? null : (int) $id;
    }
}
