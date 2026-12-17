<?php

namespace App\Modules\Core\Contracts\Data;

use Carbon\CarbonImmutable;

/**
 * One SAP incoming payment (ORCT) applied to one invoice (RCT2 line), as the
 * robot's recaudos batch brings it. Read through InvoicePayments.
 */
final readonly class InvoicePayment
{
    /**
     * @param  string  $invoiceNumber  The invoice number (OINV.DocNum), as Invoice::$documentNumber with document type 13.
     * @param  string  $clientCode  The SAP code of the invoice's client: match on it too, since two numbering series can repeat an invoice number.
     * @param  int  $paymentNumber  The payment number in SAP (ORCT.DocNum).
     * @param  int  $line  The line of the payment that applies it (RCT2.InvoiceId).
     * @param  CarbonImmutable  $paidOn  The payment date (ORCT.DocDate), a calendar day in America/Bogota.
     * @param  float  $appliedAmount  The amount applied to the invoice (RCT2.SumApplied), VAT included, in Colombian pesos.
     * @param  CarbonImmutable  $createdAt  When the payment was created in SAP (ORCT.CreateDate and CreateTS), in America/Bogota.
     */
    public function __construct(
        public string $invoiceNumber,
        public string $clientCode,
        public int $paymentNumber,
        public int $line,
        public CarbonImmutable $paidOn,
        public float $appliedAmount,
        public CarbonImmutable $createdAt,
    ) {}
}
