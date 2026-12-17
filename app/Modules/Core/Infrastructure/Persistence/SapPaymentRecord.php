<?php

namespace App\Modules\Core\Infrastructure\Persistence;

use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A row of "sap_payments": one SAP incoming payment line applied to an
 * invoice, from the robot's recaudos batch (ImportSapPayments).
 *
 * @property int $id
 * @property CompanyCode $company
 * @property int $payment_entry
 * @property int $line
 * @property int $payment_number
 * @property CarbonImmutable $paid_on
 * @property bool $cancelled
 * @property string|null $invoice_number
 * @property string $client_code
 * @property string $applied_amount
 * @property string|null $sap_created_at Bogotá wall time, "Y-m-d H:i:s"; kept as text so the app timezone never shifts it.
 * @property int $load_id
 */
#[Table(name: 'sap_payments')]
#[Fillable([
    'company', 'payment_entry', 'line', 'payment_number', 'paid_on', 'cancelled',
    'invoice_number', 'client_code', 'applied_amount', 'sap_created_at', 'load_id',
])]
final class SapPaymentRecord extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company' => CompanyCode::class,
            'payment_entry' => 'integer',
            'line' => 'integer',
            'payment_number' => 'integer',
            'paid_on' => 'immutable_date',
            'cancelled' => 'boolean',
            'applied_amount' => 'decimal:2',
            'load_id' => 'integer',
        ];
    }
}
