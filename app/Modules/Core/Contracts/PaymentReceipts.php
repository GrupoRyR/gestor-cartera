<?php

namespace App\Modules\Core\Contracts;

use App\Modules\Core\Contracts\Data\PaymentReceipt;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;

/**
 * The payment receipts (soportes) clients sent by a close, for the month-end
 * circularization: a receipt dated by the close whose payment SAP has not
 * applied yet still lists its invoices, so cartera checks it before sending.
 *
 * Implemented by Soportes; tests use Tests\Fakes\FakePaymentReceipts. Not
 * user-scoped: callers authorize.
 */
interface PaymentReceipts
{
    /**
     * The receipts of $company paid on or before the calendar day of
     * $onOrBefore in America/Bogota (its time and zone do not matter),
     * pending or applied, never rejected. Ordered by payment date and then
     * by receipt id; [] when there are none.
     *
     * @return list<PaymentReceipt>
     */
    public function byClose(CompanyCode $company, CarbonImmutable $onOrBefore): array;
}
