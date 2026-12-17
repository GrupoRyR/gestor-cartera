<?php

namespace App\Modules\Core\Infrastructure\Ingest;

use App\Modules\Core\Contracts\Data\LoadRecord;
use App\Modules\Core\Contracts\Enums\Dataset;
use App\Modules\Core\Contracts\Events\BatchAccepted;
use App\Modules\Core\Contracts\IngestaSink;
use App\Modules\Core\Infrastructure\Persistence\SapPaymentRecord;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Keeps the SAP payments of a recaudos batch accepted by Ingesta, of SGX or
 * SDC: one sap_payments row per (company, payment, line). Each batch is a
 * moving window (the month so far plus the last 7 days of the previous one),
 * so rows are upserted and never deleted: a payment a newer window no
 * longer brings stays as it was last seen.
 *
 * A row last written by a newer load is never overwritten by an older one
 * retried late. Two imports of the same company never run at once (a lock
 * per company). Comisiones stages the same batch on its own.
 */
final class ImportSapPayments implements ShouldQueue
{
    /** Prefix of the per-company lock key, followed by the company code. */
    public const string LOCK_PREFIX = 'sap-payments-import:';

    /** Rows written per statement. */
    private const int CHUNK = 500;

    /** Seconds a job that found the lock taken waits before its next try. */
    private const int RELEASE_AFTER = 60;

    /** Seconds before the lock expires on its own, so a killed worker never keeps it. */
    private const int EXPIRE_AFTER = 900;

    /** Minutes after it is queued during which a job keeps retrying the lock. */
    private const int RETRY_MINUTES = 30;

    /** SAP writes ORCT.CreateDate and CreateTS in Bogotá time. */
    private const string SAP_TIMEZONE = 'America/Bogota';

    public function __construct(
        private readonly IngestaSink $sink,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * Only recaudos batches with rows are queued.
     */
    public function shouldQueue(BatchAccepted $event): bool
    {
        return $event->load->dataset === Dataset::Collections && $event->load->rowCount > 0;
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(BatchAccepted $event): array
    {
        return [
            (new WithoutOverlapping(self::LOCK_PREFIX.$event->load->company->value))
                ->shared()
                ->releaseAfter(self::RELEASE_AFTER)
                ->expireAfter(self::EXPIRE_AFTER),
        ];
    }

    /**
     * How long an import that finds the company's lock taken keeps retrying.
     */
    public function retryUntil(BatchAccepted $event): DateTimeInterface
    {
        return now()->addMinutes(self::RETRY_MINUTES);
    }

    public function handle(BatchAccepted $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }

        $load = $event->load;
        $rows = [];

        foreach ($this->sink->rows($load->id) as $row) {
            $payment = $this->payment($load, $row);
            $rows[$payment['payment_entry'].'-'.$payment['line']] = $payment;
        }

        $this->db->transaction(function () use ($load, $rows): void {
            foreach (array_chunk($rows, self::CHUNK, true) as $chunk) {
                $this->upsert($load, $chunk);
            }
        });
    }

    /**
     * Writes $chunk, skipping the rows a newer load already wrote.
     *
     * @param  array<string, array<string, scalar|null>>  $chunk
     */
    private function upsert(LoadRecord $load, array $chunk): void
    {
        $newer = SapPaymentRecord::query()
            ->where('company', $load->company)
            ->whereIn('payment_entry', array_unique(array_column($chunk, 'payment_entry')))
            ->where('load_id', '>', $load->id)
            ->get(['payment_entry', 'line'])
            ->map(fn (SapPaymentRecord $row): string => $row->payment_entry.'-'.$row->line)
            ->all();

        $chunk = array_values(array_diff_key($chunk, array_flip($newer)));

        if ($chunk === []) {
            return;
        }

        SapPaymentRecord::query()->upsert(
            $chunk,
            ['company', 'payment_entry', 'line'],
            ['payment_number', 'paid_on', 'cancelled', 'invoice_number', 'client_code', 'applied_amount', 'sap_created_at', 'load_id', 'updated_at'],
        );
    }

    /**
     * The sap_payments row of a recaudos row (Ingesta already validated its types).
     *
     * @param  array<string, scalar|null>  $row
     * @return array<string, scalar|null>
     */
    private function payment(LoadRecord $load, array $row): array
    {
        $now = now()->format('Y-m-d H:i:s');
        $invoice = $row['numero_factura'] ?? null;

        return [
            'company' => $load->company->value,
            'payment_entry' => (int) $row['doc_entry_pago'],
            'line' => (int) $row['linea'],
            'payment_number' => (int) $row['numero_pago'],
            'paid_on' => (string) $row['fecha_pago'],
            'cancelled' => $row['estado_pago'] === 'anulado',
            'invoice_number' => $invoice === null || $invoice === '' ? null : (string) $invoice,
            'client_code' => (string) $row['codigo_cliente'],
            'applied_amount' => (string) $row['valor_aplicado'],
            'sap_created_at' => self::createdAt($row['fecha_creacion'] ?? null, $row['hora_creacion'] ?? null),
            'load_id' => $load->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * ORCT.CreateDate ("Y-m-d") and CreateTS (an HHMMSS integer) as Bogotá
     * wall time, "Y-m-d H:i:s"; null when either is missing or the time is
     * not a time of day.
     */
    private static function createdAt(mixed $date, mixed $time): ?string
    {
        if (! is_string($date) || $date === '' || ! is_numeric($time) || (int) $time != $time) {
            return null;
        }

        $value = (int) $time;
        [$hours, $minutes, $seconds] = [intdiv($value, 10000), intdiv($value % 10000, 100), $value % 100];

        if ($value < 0 || $hours > 23 || $minutes > 59 || $seconds > 59) {
            return null;
        }

        return CarbonImmutable::parse($date, self::SAP_TIMEZONE)
            ->setTime($hours, $minutes, $seconds)
            ->format('Y-m-d H:i:s');
    }
}
