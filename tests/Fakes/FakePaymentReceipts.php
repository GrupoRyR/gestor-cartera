<?php

namespace Tests\Fakes;

use App\Modules\Core\Contracts\Data\PaymentReceipt;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\PaymentReceipts;
use Carbon\CarbonImmutable;

/**
 * In-memory PaymentReceipts: add() the receipts of each company; byClose()
 * filters and orders as Soportes does (PaymentReceiptsTest runs the same
 * cases on both).
 */
final class FakePaymentReceipts implements PaymentReceipts
{
    private const string TIMEZONE = 'America/Bogota';

    /** @var list<array{CompanyCode, PaymentReceipt, bool}> */
    private array $receipts = [];

    /**
     * Stores $receipt of $company; a rejected one is never returned.
     */
    public function add(CompanyCode $company, PaymentReceipt $receipt, bool $rejected = false): self
    {
        $this->receipts[] = [$company, $receipt, $rejected];

        return $this;
    }

    public function byClose(CompanyCode $company, CarbonImmutable $onOrBefore): array
    {
        $lastDay = $onOrBefore->setTimezone(self::TIMEZONE)->format('Y-m-d');
        $matching = [];

        foreach ($this->receipts as [$owner, $receipt, $rejected]) {
            if ($owner === $company
                && ! $rejected
                && $receipt->paidAt->setTimezone(self::TIMEZONE)->format('Y-m-d') <= $lastDay) {
                $matching[] = $receipt;
            }
        }

        usort($matching, fn (PaymentReceipt $a, PaymentReceipt $b): int => [$a->paidAt->setTimezone(self::TIMEZONE)->format('Y-m-d'), $a->id]
            <=> [$b->paidAt->setTimezone(self::TIMEZONE)->format('Y-m-d'), $b->id]);

        return $matching;
    }
}
