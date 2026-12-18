<?php

namespace App\Modules\Core\Contracts\Enums;

use App\Modules\Core\Contracts\Enums\Concerns\HasOptions;

/**
 * Where a payment receipt returned by PaymentReceipts stands: the analyst
 * has not applied it in SAP yet, or has. Rejected receipts are never
 * returned. The values are the ones Soportes stores.
 */
enum PaymentReceiptStatus: string
{
    use HasOptions;

    case Pending = 'pendiente';

    case Applied = 'aplicado';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pendiente',
            self::Applied => 'Aplicado',
        };
    }
}
