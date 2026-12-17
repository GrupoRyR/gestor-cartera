<?php

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;

/**
 * The SAP payments applied to invoices (the robot's recaudos batch), for the
 * month-end circularization: it subtracts from the closing snapshot the
 * payments made by the close that SAP created after the snapshot was taken.
 * The snapshot already left out the payments created before it.
 *
 * Implemented by Core (EloquentInvoicePayments); tests use
 * Tests\Fakes\FakeInvoicePayments. Not user-scoped: callers authorize.
 * Payments are kept per invoice, not per installment.
 */
interface InvoicePayments
{
    /**
     * The payments of $company applied to the given invoices, dated on or
     * before $onOrBefore (a calendar day in America/Bogota, inclusive) and
     * created in SAP after $createdAfter, without cancelled ones. A payment
     * whose creation time SAP did not send is left out. Ordered by payment
     * date, payment number and line; an empty list of invoices gives [].
     *
     * @param  list<string>  $invoiceNumbers  Invoice numbers, as Invoice::$documentNumber with document type 13.
     * @return list<InvoicePayment>
     */
    public function appliedTo(CompanyCode $company, array $invoiceNumbers, CarbonImmutable $onOrBefore, CarbonImmutable $createdAfter): array;
}
