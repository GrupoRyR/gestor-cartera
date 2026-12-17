<?php

namespace App\Modules\Core\Infrastructure\Payments;

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\InvoicePayments;
use App\Modules\Core\Infrastructure\Persistence\SapPaymentRecord;
use App\Modules\Core\Infrastructure\Portfolio\ClosingSnapshot;
use Carbon\CarbonImmutable;

/**
 * InvoicePayments over sap_payments (ImportSapPayments). The closing
 * snapshot is ClosingSnapshot::find(), and "after it" means after its
 * created_at, when Core received it. Dates are compared in Bogotá: paid_on
 * is a calendar day and sap_created_at Bogotá wall time. Lines applying
 * nothing or a negative amount (reversals) are stored but never returned.
 */
final class EloquentInvoicePayments implements InvoicePayments
{
    private const string TIMEZONE = ClosingSnapshot::TIMEZONE;

    /** Invoice numbers per query, to keep the IN list short. */
    private const int CHUNK = 500;

    public function appliedAfterClose(CompanyCode $company, array $invoiceNumbers, int $year, int $month): array
    {
        $snapshot = ClosingSnapshot::find($company, $year, $month);

        if ($snapshot === null || $invoiceNumbers === []) {
            return [];
        }

        $lastDay = ClosingSnapshot::closingDate($snapshot)->format('Y-m-d');
        $takenAt = $snapshot->created_at->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s');
        $payments = [];

        foreach (array_chunk(array_values(array_unique($invoiceNumbers)), self::CHUNK) as $numbers) {
            $rows = SapPaymentRecord::query()
                ->where('company', $company)
                ->whereIn('invoice_number', $numbers)
                ->where('cancelled', false)
                ->where('applied_amount', '>', 0)
                ->where('paid_on', '<=', $lastDay)
                ->whereNotNull('sap_created_at')
                ->where('sap_created_at', '>', $takenAt)
                ->get();

            foreach ($rows as $row) {
                $payments[] = new InvoicePayment(
                    invoiceNumber: (string) $row->invoice_number,
                    clientCode: $row->client_code,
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
