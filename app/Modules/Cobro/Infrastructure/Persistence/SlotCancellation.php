<?php

namespace App\Modules\Cobro\Infrastructure\Persistence;

use App\Models\User;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of "cobro_cancelaciones": a scheduled send cancelled before it
 * started. Written by SlotCancellations.
 *
 * @property int $id
 * @property CompanyCode $company
 * @property RunKind $kind
 * @property CarbonImmutable $scheduled_for
 * @property string $reason
 * @property int|null $cancelled_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $canceller
 */
#[Table(name: 'cobro_cancelaciones')]
#[Fillable(['company', 'kind', 'scheduled_for', 'reason', 'cancelled_by'])]
final class SlotCancellation extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company' => CompanyCode::class,
            'kind' => RunKind::class,
            'scheduled_for' => 'immutable_datetime',
            'cancelled_by' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
