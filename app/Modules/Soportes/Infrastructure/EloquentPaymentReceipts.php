<?php

namespace App\Modules\Soportes\Infrastructure;

use App\Modules\Core\Contracts\Data\PaymentReceipt;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\PaymentReceiptStatus;
use App\Modules\Core\Contracts\PaymentReceipts;
use App\Modules\Soportes\Domain\ReceiptStatus;
use App\Modules\Soportes\Infrastructure\Models\Receipt;
use App\Modules\Soportes\Infrastructure\Models\ReceiptInvoice;
use Carbon\CarbonImmutable;

/**
 * Core's PaymentReceipts, read from the soportes table. The (company,
 * status) index serves the filter; the invoices come in one more query.
 */
final class EloquentPaymentReceipts implements PaymentReceipts
{
    private const string TIMEZONE = 'America/Bogota';

    public function byClose(CompanyCode $company, CarbonImmutable $onOrBefore): array
    {
        // As the date cast stores it, never through DATE(), so the index serves it.
        $lastDay = (new Receipt)->fromDateTime($onOrBefore->setTimezone(self::TIMEZONE)->format('Y-m-d'));

        return Receipt::query()
            ->with(['invoices' => fn ($invoices) => $invoices->orderBy('id')])
            ->where('company', $company->value)
            ->whereIn('status', [ReceiptStatus::Pending->value, ReceiptStatus::Applied->value])
            ->where('paid_at', '<=', $lastDay)
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Receipt $receipt): PaymentReceipt => new PaymentReceipt(
                id: $receipt->id,
                clientId: $receipt->client_id,
                clientCode: $receipt->client_code,
                amount: (float) $receipt->amount,
                paidAt: CarbonImmutable::parse($receipt->paid_at->format('Y-m-d'), self::TIMEZONE),
                status: PaymentReceiptStatus::from($receipt->status->value),
                reviewedAt: $receipt->reviewed_at?->setTimezone(self::TIMEZONE),
                invoiceNumbers: $receipt->invoices->map(fn (ReceiptInvoice $invoice): string => $invoice->document_number)->values()->all(),
            ))
            ->values()
            ->all();
    }
}
