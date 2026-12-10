<?php

namespace App\Modules\Soportes\Infrastructure\Models;

use App\Models\User;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Soportes\Database\Factories\ReceiptFactory;
use App\Modules\Soportes\Domain\PaymentMethod;
use App\Modules\Soportes\Domain\ReceiptStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A payment receipt (soportes). The client fields are copies taken at
 * upload; client_id is Core's client id, read live only to decide whether an
 * advisor may open the receipt. amount is a decimal string with two places,
 * as the database returns it.
 *
 * @property int $id
 * @property CompanyCode $company
 * @property int $client_id
 * @property string $client_code
 * @property string $client_name
 * @property int|null $advisor_code
 * @property string $amount
 * @property CarbonImmutable $paid_at
 * @property PaymentMethod|null $method
 * @property string|null $note
 * @property ReceiptStatus $status
 * @property int|null $possible_duplicate_of An earlier receipt with the same file, or the same client, amount and payment date.
 * @property string|null $receipt_number
 * @property string|null $rejection_reason
 * @property int $uploaded_by
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property-read CarbonImmutable $created_at
 * @property-read Collection<int, ReceiptInvoice> $invoices
 * @property-read Collection<int, ReceiptFile> $files
 * @property-read Receipt|null $possibleDuplicate
 * @property-read User $uploader
 * @property-read User|null $reviewer
 */
#[UseFactory(ReceiptFactory::class)]
final class Receipt extends Model
{
    /** @use HasFactory<ReceiptFactory> */
    use HasFactory;

    protected $table = 'soportes';

    protected $fillable = [
        'company', 'client_id', 'client_code', 'client_name', 'advisor_code', 'amount', 'paid_at', 'method', 'note',
        'status', 'possible_duplicate_of', 'receipt_number', 'rejection_reason', 'uploaded_by', 'reviewed_by', 'reviewed_at',
    ];

    /**
     * A new receipt is pending; the column default says the same, this keeps
     * the attribute set before the first save.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pendiente',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'company' => CompanyCode::class,
            'client_id' => 'integer',
            'advisor_code' => 'integer',
            'amount' => 'decimal:2',
            'paid_at' => 'date',
            'method' => PaymentMethod::class,
            'status' => ReceiptStatus::class,
            'possible_duplicate_of' => 'integer',
            'uploaded_by' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ReceiptInvoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(ReceiptInvoice::class, 'soporte_id');
    }

    /**
     * @return HasMany<ReceiptFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(ReceiptFile::class, 'soporte_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function possibleDuplicate(): BelongsTo
    {
        return $this->belongsTo(self::class, 'possible_duplicate_of');
    }

    /**
     * The id of the earlier receipt this one may duplicate, while that
     * receipt is not rejected: once it is, the mark no longer holds. Load
     * possibleDuplicate first to avoid one query per receipt.
     */
    public function standingDuplicateOf(): ?int
    {
        $original = $this->possibleDuplicate;

        return $original === null || $original->status === ReceiptStatus::Rejected ? null : $original->id;
    }

    /**
     * Users are soft-deleted; the receipt still names who uploaded it.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    /**
     * Receipts still waiting for the analyst.
     *
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', ReceiptStatus::Pending->value);
    }

    /**
     * Receipts of the company, not rejected, that may be the same payment:
     * one of these files (sha256), or the same client, amount and payment
     * date. The date is compared as the date cast stores it, never through
     * DATE(), so the (company, client_id, paid_at) index serves it.
     *
     * @param  Builder<self>  $query
     * @param  list<string>  $hashes
     */
    public function scopeMatching(Builder $query, CompanyCode $company, int $clientId, string $amount, CarbonInterface $paidAt, array $hashes): void
    {
        $query->where('company', $company->value)
            ->where('status', '!=', ReceiptStatus::Rejected->value)
            ->where(fn (Builder $match) => $match
                ->whereHas('files', fn (Builder $files) => $files->whereIn('sha256', $hashes))
                ->orWhere(fn (Builder $same) => $same
                    ->where('client_id', $clientId)
                    ->where('amount', $amount)
                    ->where('paid_at', $this->fromDateTime($paidAt->format('Y-m-d')))));
    }

    /**
     * Receipts of these companies; none for an empty list.
     *
     * @param  Builder<self>  $query
     * @param  list<CompanyCode>  $codes
     */
    public function scopeForCompanies(Builder $query, array $codes): void
    {
        $query->whereIn('company', array_map(fn (CompanyCode $code): string => $code->value, $codes));
    }
}
