<?php

namespace Tests\Fakes;

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\InvoicePayments;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * In-memory InvoicePayments: add() the SAP payments and closeTakenAt() the
 * moment each closing snapshot was received; appliedAfterClose() filters as
 * Core does (InvoicePaymentsTest runs the same cases on both). A month
 * without closeTakenAt() has no closing snapshot.
 */
final class FakeInvoicePayments implements InvoicePayments
{
    private const string TIMEZONE = 'America/Bogota';

    /** @var list<array{CompanyCode, InvoicePayment, bool}> */
    private array $payments = [];

    /** @var array<string, CarbonImmutable> By "{company}-{year}-{month}". */
    private array $closes = [];

    /**
     * Stores $payment of $company; a cancelled one, or one applying nothing
     * or a negative amount, is never returned.
     */
    public function add(CompanyCode $company, InvoicePayment $payment, bool $cancelled = false): self
    {
        $this->payments[] = [$company, $payment, $cancelled];

        return $this;
    }

    /**
     * The closing snapshot of $month of $year for $company was received at $takenAt.
     */
    public function closeTakenAt(CompanyCode $company, int $year, int $month, CarbonImmutable $takenAt): self
    {
        $this->closes["{$company->value}-{$year}-{$month}"] = $takenAt;

        return $this;
    }

    public function appliedAfterClose(CompanyCode $company, array $invoiceNumbers, int $year, int $month): array
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException("The month must be between 1 and 12, {$month} given.");
        }

        $takenAt = $this->closes["{$company->value}-{$year}-{$month}"] ?? null;

        if ($takenAt === null || $invoiceNumbers === []) {
            return [];
        }

        $lastDay = CarbonImmutable::create($year, $month, 1, 0, 0, 0, self::TIMEZONE)->endOfMonth()->format('Y-m-d');
        $matching = [];

        foreach ($this->payments as [$owner, $payment, $cancelled]) {
            if ($owner === $company
                && ! $cancelled
                && $payment->appliedAmount > 0
                && in_array($payment->invoiceNumber, $invoiceNumbers, true)
                && $payment->paidOn->setTimezone(self::TIMEZONE)->format('Y-m-d') <= $lastDay
                && $payment->createdAt->greaterThan($takenAt)) {
                $matching[] = $payment;
            }
        }

        usort($matching, fn (InvoicePayment $a, InvoicePayment $b): int => [$a->paidOn->format('Y-m-d'), $a->paymentNumber, $a->line]
            <=> [$b->paidOn->format('Y-m-d'), $b->paymentNumber, $b->line]);

        return $matching;
    }
}
