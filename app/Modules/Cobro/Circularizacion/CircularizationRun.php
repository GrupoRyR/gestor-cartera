<?php

namespace App\Modules\Cobro\Circularizacion;

use App\Modules\Cobro\Application\Runs\RunDefinition;
use App\Modules\Cobro\Domain\Copies\CopyRecipients;
use App\Modules\Cobro\Domain\Runs\Candidate;
use App\Modules\Cobro\Domain\Runs\NoticeData;
use App\Modules\Cobro\Domain\Runs\RenderedMail;
use App\Modules\Cobro\Domain\Runs\RunCalendar;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Copies\CopyStore;
use App\Modules\Cobro\Infrastructure\Mail\NoticeRenderer;
use App\Modules\Cobro\Infrastructure\Templates\TemplateStore;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\CarteraRepository;
use App\Modules\Core\Contracts\Data\Advisor;
use App\Modules\Core\Contracts\Data\ClientQuery;
use App\Modules\Core\Contracts\Data\ClientSummary;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Data\PaymentReceipt;
use App\Modules\Core\Contracts\Enums\ClientStatus;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\PaymentReceiptStatus;
use App\Modules\Core\Contracts\PaymentReceipts;
use App\Support\Calendar\ColombianHolidays;
use Carbon\CarbonImmutable;

/**
 * 4.2: once a month (the slot of config cobro.circularizacion: the 5th
 * business day at 09:00, Bogotá time; it goes out by the «Enviar
 * circularización» button), each client with a balance gets the statement of
 * every open item in the closing snapshot of the month before
 * (CarteraRepository::closingSnapshot), in the format its company sends
 * today (cobro::circularizacion.estado-cartera). The mail copies (Cc) the
 * same recipients as the company's weekly collection (CopyStore); a test
 * send copies nobody.
 *
 * cutoffFor() is the last day of the month before, while that month's
 * closing snapshot exists. A run planned with a month-end cutoff reads that
 * snapshot to the last send; one planned without (--con-corte-actual)
 * reads the latest load. The client's contacts, status and advisor are
 * always current. With the closing snapshot, the SAP payments made by the
 * close that SAP created after it are taken off (PaidByClose).
 *
 * A client in legal collection (ClientStatus::Legal) is never mailed: it
 * stays in the run as excluded, with the reason, as in the weekly run.
 *
 * The draft mechanism stays for a future format change: while
 * cobro.circularizacion.draft is true the scheduled run sends nothing and
 * the mails say "Borrador".
 */
final class CircularizationRun implements RunDefinition
{
    public const string VIEW = 'cobro::circularizacion.estado-cartera';

    public function __construct(
        private readonly CarteraRepository $cartera,
        private readonly TemplateStore $templates,
        private readonly NoticeRenderer $renderer,
        private readonly CopyStore $copies,
        private readonly ColombianHolidays $holidays,
        private readonly PaidByClose $paidByClose,
        private readonly PaymentReceipts $receipts,
    ) {}

    /**
     * What the last planning of each company and close left for its
     * review (closeReview()), by self::closeKey().
     *
     * @var array<string, array{paid: list<PaidInvoice>, mailed: array<int, list<string>>, names: array<int, string>}>
     */
    private array $plannedCloses = [];

    /**
     * Which business day of the month the run goes out
     * (config cobro.circularizacion.business_day).
     */
    public static function businessDay(): int
    {
        return (int) config('cobro.circularizacion.business_day', 5);
    }

    public function kind(): RunKind
    {
        return RunKind::Circularization;
    }

    public function companies(): array
    {
        $configured = array_map('strval', (array) config('cobro.circularizacion.companies', []));

        return array_values(array_filter(CompanyCode::cases(), fn (CompanyCode $company): bool => in_array($company->value, $configured, true)));
    }

    public function sendsOnSchedule(): bool
    {
        return ! $this->isDraft();
    }

    public function isDraft(): bool
    {
        return (bool) config('cobro.circularizacion.draft', false);
    }

    public function nextRunAt(CompanyCode $company, CarbonImmutable $now): CarbonImmutable
    {
        return RunCalendar::nextBusinessDayOfMonth(
            $now->setTimezone(CobroServiceProvider::TIMEZONE),
            self::businessDay(),
            (string) config('cobro.circularizacion.time', '09:00'),
            $this->holidays,
        );
    }

    /**
     * The last day of the month before $runAt (Bogotá), while the closing
     * snapshot of that month exists for $company; null until it arrives.
     */
    public function cutoffFor(CompanyCode $company, CarbonImmutable $runAt): ?CarbonImmutable
    {
        $close = self::closeBefore($runAt);

        return $this->cartera->closingSnapshot($company, $close->year, $close->month) === null ? null : $close;
    }

    /**
     * The slot of the month of $now: its configured business day at the
     * configured time (Bogotá). The scheduled run and any manual run of the
     * month share it, so a month has one run per company.
     */
    public static function slotOf(CarbonImmutable $now, ColombianHolidays $holidays): CarbonImmutable
    {
        return RunCalendar::businessDayOfMonth(
            $now->setTimezone(CobroServiceProvider::TIMEZONE),
            self::businessDay(),
            (string) config('cobro.circularizacion.time', '09:00'),
            $holidays,
        );
    }

    /**
     * The last day of the month before $runAt, at the start of the day in
     * Bogotá.
     */
    public static function closeBefore(CarbonImmutable $runAt): CarbonImmutable
    {
        return $runAt->setTimezone(CobroServiceProvider::TIMEZONE)->startOfMonth()->subDay();
    }

    /**
     * Each client with a balance whose open items still add up to a debt;
     * the amount is that net total.
     */
    public function candidates(CompanyCode $company, ?CarbonImmutable $cutoff = null): iterable
    {
        [$cartera, $close] = $this->snapshot($company, $cutoff);
        $copies = $this->copies->for($company);
        $clients = [];
        $open = [];

        foreach ($cartera->allClients(new ClientQuery(companies: [$company])) as $client) {
            if ($client->balance > 0) {
                $clients[$client->id] = $client;
                $open[$client->id] = ['code' => $client->code, 'items' => self::open($cartera->openInvoices($client->id))];
            }
        }

        // One payments query for the whole company.
        $subtracted = $this->paidByClose($company, $close, $open);
        $owing = array_filter($subtracted['items'], fn (array $items): bool => self::owes($items));

        if ($close !== null) {
            $this->plannedCloses[self::closeKey($company, $close)] = [
                'paid' => $subtracted['paid'],
                'mailed' => array_map(fn (array $items): array => array_map(fn (Invoice $invoice): string => $invoice->documentNumber, $items), $owing),
                'names' => array_map(fn (ClientSummary $client): string => $client->name, $clients),
            ];
        }

        foreach ($clients as $client) {
            $items = $owing[$client->id] ?? null;

            if ($items === null) {
                continue;
            }

            $detail = $cartera->client($client->id);
            $emails = $detail?->emails() ?? [];

            yield new Candidate(
                $client,
                $emails,
                self::total($items),
                count($items),
                CopyRecipients::resolve($copies, self::advisorEmail($client->advisor), $detail?->group, $emails),
                $client->status === ClientStatus::Legal ? __('cobro::envios.excluido_juridico') : null,
            );
        }
    }

    /**
     * Every open item of the client, credit notes included so the total is
     * what the client owes (the weekly mail's rule), while that total is a
     * debt.
     */
    public function notice(int $clientId, ?CarbonImmutable $cutoff = null): ?NoticeData
    {
        $company = $this->cartera->asSystem()->client($clientId)?->summary->company;

        if ($company === null) {
            return null;
        }

        [$cartera, $close] = $this->snapshot($company, $cutoff);
        $client = $cartera->client($clientId);

        if ($client === null) {
            return null;
        }

        $summary = $client->summary;
        $open = $this->paidByClose($company, $close, [
            $clientId => ['code' => $summary->code, 'items' => self::open($cartera->openInvoices($clientId))],
        ])['items'][$clientId];

        if (! self::owes($open)) {
            return null;
        }

        $advisorNames = $summary->advisor === null ? [] : [$summary->advisor->code => $summary->advisor->name];
        $others = array_diff(array_filter(array_map(fn (Invoice $invoice): ?int => $invoice->advisorCode, $open)), array_keys($advisorNames));

        // The advisor list is read only when an invoice belongs to another
        // advisor than the client's.
        if ($others !== []) {
            foreach ($cartera->advisors() as $advisor) {
                if ($advisor->company === $summary->company) {
                    $advisorNames[$advisor->code] ??= $advisor->name;
                }
            }
        }

        return new NoticeData(
            clientName: $summary->name,
            taxId: $summary->taxId,
            invoices: $open,
            cutoffDate: $cartera->totals(new ClientQuery(companies: [$summary->company]))->cutoffDate,
            clientCode: $summary->code,
            group: $client->group,
            paymentTerms: $client->paymentTerms,
            advisorNames: $advisorNames,
            advisorCode: $summary->advisor?->code,
            advisorEmail: self::advisorEmail($summary->advisor),
        );
    }

    /**
     * The mail with its carbon copies; a test send goes to the user only,
     * so it copies nobody.
     */
    public function render(Company $company, NoticeData $notice, bool $test = false): RenderedMail
    {
        $mail = $this->renderer->render(
            self::VIEW,
            $company,
            $notice,
            $this->templates->for($company->code, RunKind::Circularization),
            test: $test,
            draft: $this->isDraft(),
        );

        if ($test) {
            return $mail;
        }

        return $mail->withCc(CopyRecipients::resolve($this->copies->for($company->code), $notice->advisorEmail, $notice->group));
    }

    /**
     * The cartera a run with $cutoff reads, and the close it reads: the
     * closing snapshot of that month when $cutoff is a month's last day and
     * the snapshot exists; otherwise the latest load (a run planned with
     * --con-corte-actual) and no close.
     *
     * @return array{CarteraRepository, ?CarbonImmutable}
     */
    private function snapshot(CompanyCode $company, ?CarbonImmutable $cutoff): array
    {
        if ($cutoff !== null && $cutoff->day === $cutoff->daysInMonth) {
            $closing = $this->cartera->closingSnapshot($company, $cutoff->year, $cutoff->month);

            if ($closing !== null) {
                return [$closing, $cutoff];
            }
        }

        return [$this->cartera->asSystem(), null];
    }

    /**
     * The open items of each client after the SAP payments made by $close
     * (PaidByClose), and what each payment took off; as they are without a
     * close. candidates() and notice() both go through here, so the preview
     * row and the mail agree.
     *
     * @param  array<int, array{code: string, items: list<Invoice>}>  $clients  By client id.
     * @return array{items: array<int, list<Invoice>>, paid: list<PaidInvoice>} Items by client id.
     */
    private function paidByClose(CompanyCode $company, ?CarbonImmutable $close, array $clients): array
    {
        if ($close === null) {
            return ['items' => array_map(fn (array $client): array => $client['items'], $clients), 'paid' => []];
        }

        return $this->paidByClose->subtract($company, $close, $clients);
    }

    /**
     * The review of $close for $company that the circularization preview
     * shows next to its plan: what the SAP payments took off, and the
     * supports dated by the close (PaymentReceipts::byClose) of clients
     * still in the circularization whose invoices are still in the mail, or
     * that list no invoice. Null until candidates() planned that company
     * with that close in this instance.
     *
     * It reuses what the planning read, because a second pass over every
     * client is what makes the preview slow. Only RunPreviewController reads
     * it, right after RunPlanner::plan() in the same request: the send, the
     * console and the queue never do. The instance lives as long as the
     * process (RunDefinitions is a singleton), so a long-lived worker would
     * keep a stale review; none reads it.
     */
    public function closeReview(CompanyCode $company, CarbonImmutable $close): ?CloseReview
    {
        $planned = $this->plannedCloses[self::closeKey($company, $close)] ?? null;

        if ($planned === null) {
            return null;
        }

        $receipts = array_values(array_filter(
            $this->receipts->byClose($company, $close),
            fn (PaymentReceipt $receipt): bool => self::toCheck($receipt, $close)
                && isset($planned['mailed'][$receipt->clientId])
                && ($receipt->invoiceNumbers === [] || array_intersect($receipt->invoiceNumbers, $planned['mailed'][$receipt->clientId]) !== []),
        ));

        return new CloseReview($planned['paid'], $receipts, $planned['names']);
    }

    /**
     * Whether cartera checks $receipt at $close: a pending one always; an
     * applied one only when it was paid in the month of the close or applied
     * after it, so a support applied in an earlier month does not come back
     * every month. "After the close" starts at 00:00 (Bogotá) of the next
     * day: Cobro has no contract that gives the time Core received the
     * closing snapshot, and that day boundary, minutes before the snapshot,
     * lists a little more rather than less.
     */
    private static function toCheck(PaymentReceipt $receipt, CarbonImmutable $close): bool
    {
        if ($receipt->status === PaymentReceiptStatus::Pending) {
            return true;
        }

        $close = $close->setTimezone(CobroServiceProvider::TIMEZONE);

        return $receipt->paidAt->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m') === $close->format('Y-m')
            || ($receipt->reviewedAt !== null && $receipt->reviewedAt->greaterThanOrEqualTo($close->startOfDay()->addDay()));
    }

    private static function closeKey(CompanyCode $company, CarbonImmutable $close): string
    {
        return $company->value.'|'.$close->format('Y-m-d');
    }

    /**
     * The e-mail the advisor is copied at: none when SAP lists the advisor
     * as inactive (someone who left the company).
     */
    private static function advisorEmail(?Advisor $advisor): ?string
    {
        return $advisor !== null && $advisor->active ? $advisor->email : null;
    }

    /**
     * The items that still carry a balance, credit notes included.
     *
     * @param  list<Invoice>  $invoices
     * @return list<Invoice>
     */
    private static function open(array $invoices): array
    {
        return array_values(array_filter($invoices, fn (Invoice $invoice): bool => abs($invoice->balance) >= 0.005));
    }

    /**
     * @param  list<Invoice>  $invoices
     */
    private static function total(array $invoices): float
    {
        return array_sum(array_map(fn (Invoice $invoice): float => $invoice->balance, $invoices));
    }

    /**
     * Whether the items add up to a debt (a client whose credit notes cover
     * its invoices has nothing to confirm).
     *
     * @param  list<Invoice>  $invoices
     */
    private static function owes(array $invoices): bool
    {
        return self::total($invoices) >= 0.005;
    }
}
