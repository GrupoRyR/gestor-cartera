<?php

namespace App\Modules\Cobro\Circularizacion;

use Carbon\CarbonImmutable;

/**
 * What one SAP payment line took off an invoice of the circularization
 * (PaidByClose): at most what the invoice still owed, so the lines of an
 * invoice add up to its subtraction.
 */
final readonly class PaidInvoice
{
    /**
     * @param  int  $clientId  Core's client id.
     * @param  string  $clientCode  The client's SAP code.
     * @param  string  $invoiceNumber  The invoice, as Invoice::$documentNumber.
     * @param  int  $paymentNumber  The SAP payment number (ORCT.DocNum).
     * @param  int  $line  The payment line.
     * @param  CarbonImmutable  $paidOn  The payment date, America/Bogota.
     * @param  int  $cents  What it took off, in integer cents of Colombian pesos.
     */
    public function __construct(
        public int $clientId,
        public string $clientCode,
        public string $invoiceNumber,
        public int $paymentNumber,
        public int $line,
        public CarbonImmutable $paidOn,
        public int $cents,
    ) {}
}
