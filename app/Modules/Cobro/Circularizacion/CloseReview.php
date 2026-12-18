<?php

namespace App\Modules\Cobro\Circularizacion;

use App\Modules\Core\Contracts\Data\PaymentReceipt;

/**
 * What cartera checks in the circularization preview before sending a
 * month's close (CircularizationRun::closeReview()):
 *
 * - $paid: what each SAP payment dated by the close, applied after the
 *   closing snapshot, took off an invoice (PaidByClose);
 * - $receipts: the supports dated by the close of clients still in the
 *   circularization whose invoices are still in the mail, or that list no
 *   invoice; pending ones, and applied ones paid in the month of the close
 *   or applied after it. No SAP payment was subtracted for them. Oldest
 *   first.
 *
 * Amounts add up in integer cents.
 */
final readonly class CloseReview
{
    /**
     * @param  list<PaidInvoice>  $paid
     * @param  list<PaymentReceipt>  $receipts
     * @param  array<int, string>  $clientNames  By client id, for every client of $paid and $receipts.
     */
    public function __construct(
        public array $paid,
        public array $receipts,
        private array $clientNames,
    ) {}

    public function clientName(int $clientId): string
    {
        return $this->clientNames[$clientId] ?? '';
    }

    public function paidCents(): int
    {
        return array_sum(array_map(fn (PaidInvoice $paid): int => $paid->cents, $this->paid));
    }

    public function receiptCents(): int
    {
        return array_sum(array_map(fn (PaymentReceipt $receipt): int => self::cents($receipt->amount), $this->receipts));
    }

    public static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
