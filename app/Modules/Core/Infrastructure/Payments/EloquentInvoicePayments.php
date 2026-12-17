<?php

namespace App\Modules\Core\Infrastructure\Payments;

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\InvoicePayments;
use App\Modules\Core\Infrastructure\Persistence\SapPaymentRecord;
use Carbon\CarbonImmutable;

/**
 * InvoicePayments over sap_payments (ImportSapPayments). Dates are compared
 * in Bogotá: paid_on is a calendar day and sap_created_at Bogotá wall time.
 */
final class EloquentInvoicePayments implements InvoicePayments
{
    private const string TIMEZONE = 'America/Bogota';

    /** Invoice numbers per query, to keep the IN list short. */
    private const int CHUNK = 500;

    public function appliedTo(CompanyCode $company, array $invoiceNumbers, CarbonImmutable $onOrBefore, CarbonImmutable $createdAfter): array
    {
        $payments = [];

        foreach (array_chunk(array_values(array_unique($invoiceNumbers)), self::CHUNK) as $numbers) {
            $rows = SapPaymentRecord::query()
                ->where('company', $company)
                ->whereIn('invoice_number', $numbers)
                ->where('cancelled', false)
                ->where('paid_on', '<=', $onOrBefore->setTimezone(self::TIMEZONE)->format('Y-m-d'))
                ->whereNotNull('sap_created_at')
                ->where('sap_created_at', '>', $createdAfter->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s'))
                ->get();

            foreach ($rows as $row) {
                $payments[] = new InvoicePayment(
                    invoiceNumber: (string) $row->invoice_number,
                    paymentNumber: $row->payment_number,
                    line: $row->line,
                    paidOn: CarbonImmutable::parse($row->paid_on->format('Y-m-d'), self::TIMEZONE),
                    appliedAmount: (float) $row->applied_amount,
                    createdAt: CarbonImmutable::parse((string) $row->sap_created_at, self::TIMEZONE),
                );
            }
        }

        usort($payments, fn (InvoicePayment $a, InvoicePayment $b): int => [$a->paidOn->format('Y-m-d'), $a->paymentNumber, $a->line]
            <=> [$b->paidOn->format('Y-m-d'), $b->paymentNumber, $b->line]);

        return $payments;
    }
}
