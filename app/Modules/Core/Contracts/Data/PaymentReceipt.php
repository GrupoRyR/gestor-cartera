<?php

namespace App\Modules\Core\Contracts\Data;

use App\Modules\Core\Contracts\Enums\PaymentReceiptStatus;
use Carbon\CarbonImmutable;

/**
 * A payment receipt (soporte) a client sent, as Soportes keeps it. Read
 * through PaymentReceipts.
 */
final readonly class PaymentReceipt
{
    /**
     * @param  int  $id  The receipt id in Soportes.
     * @param  int  $clientId  Core's client id (ClientSummary::$id).
     * @param  string  $clientCode  The client's SAP code, copied at upload.
     * @param  float  $amount  The amount paid, in Colombian pesos.
     * @param  CarbonImmutable  $paidAt  The payment date the receipt shows, a calendar day in America/Bogota.
     * @param  PaymentReceiptStatus  $status  Pending, or applied in SAP by the analyst.
     * @param  CarbonImmutable|null  $reviewedAt  When the analyst applied it; null while pending.
     * @param  list<string>  $invoiceNumbers  The invoices the receipt covers, as Invoice::$documentNumber; may be empty.
     */
    public function __construct(
        public int $id,
        public int $clientId,
        public string $clientCode,
        public float $amount,
        public CarbonImmutable $paidAt,
        public PaymentReceiptStatus $status,
        public ?CarbonImmutable $reviewedAt,
        public array $invoiceNumbers,
    ) {}
}
