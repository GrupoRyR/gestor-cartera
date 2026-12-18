<?php

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use InvalidArgumentException;

/**
 * The SAP payments applied to invoices (the robot's recaudos batch), for the
 * month-end circularization. The closing snapshot of a month
 * (CarteraRepository::closingSnapshot()) already left out the payments SAP
 * had when it was taken; this gives the ones made by the close that SAP
 * created after it, so the circularization subtracts them too.
 *
 * Implemented by Core (EloquentInvoicePayments); tests use
 * Tests\Fakes\FakeInvoicePayments. Not user-scoped: callers authorize.
 * Payments are kept per invoice, not per installment.
 */
interface InvoicePayments
{
    /**
     * The payments of $company applied to the given invoices, dated on or
     * before the last day of $month of $year (Bogotá) and created in SAP
     * after Core received the closing snapshot of that month, without
     * cancelled ones or lines applying nothing or a negative amount
     * (reversals). A payment whose creation time SAP did not send is left
     * out. [] when the month has no closing snapshot or the list is empty.
     * Ordered by payment date, payment number and line.
     *
     * Known limit: "after the snapshot" is measured against when Core
     * received it (portfolio_loads.created_at), not when the robot queried
     * SAP, which happens around 00:00 with up to about 30 minutes before
     * reception. A payment created in SAP in that gap is neither in the
     * snapshot nor returned here, so its invoice keeps too high a balance.
     * The real fix is for the robot to send its extraction time with the
     * load; not done yet.
     *
     * @param  list<string>  $invoiceNumbers  Invoice numbers, as Invoice::$documentNumber with document type 13.
     * @return list<InvoicePayment>
     *
     * @throws InvalidArgumentException When $month is not 1 to 12.
     */
    public function appliedAfterClose(CompanyCode $company, array $invoiceNumbers, int $year, int $month): array;
}
