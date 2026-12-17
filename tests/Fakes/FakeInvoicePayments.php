<?php

namespace Tests\Fakes;

use App\Modules\Core\Contracts\Data\InvoicePayment;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\InvoicePayments;
use Carbon\CarbonImmutable;

/**
 * In-memory InvoicePayments: add() the SAP payments, appliedTo() filters
 * them as Core does (InvoicePaymentsTest runs the same cases on both).
 */
final class FakeInvoicePayments implements InvoicePayments
{
    private const string TIMEZONE = 'America/Bogota';

    /** @var list<array{CompanyCode, InvoicePayment, bool}> */
    private array $payments = [];

    /**
     * Stores $payment of $company; a cancelled one is never returned.
     */
    public function add(CompanyCode $company, InvoicePayment $payment, bool $cancelled = false): self
    {
        $this->payments[] = [$company, $payment, $cancelled];

        return $this;
    }

    public function appliedTo(CompanyCode $company, array $invoiceNumbers, CarbonImmutable $onOrBefore, CarbonImmutable $createdAfter): array
    {
        $lastDay = $onOrBefore->setTimezone(self::TIMEZONE)->format('Y-m-d');
        $matching = [];

        foreach ($this->payments as [$owner, $payment, $cancelled]) {
            if ($owner === $company
                && ! $cancelled
                && in_array($payment->invoiceNumber, $invoiceNumbers, true)
                && $payment->paidOn->setTimezone(self::TIMEZONE)->format('Y-m-d') <= $lastDay
                && $payment->createdAt->greaterThan($createdAfter)) {
                $matching[] = $payment;
            }
        }

        usort($matching, fn (InvoicePayment $a, InvoicePayment $b): int => [$a->paidOn->format('Y-m-d'), $a->paymentNumber, $a->line]
            <=> [$b->paidOn->format('Y-m-d'), $b->paymentNumber, $b->line]);

        return $matching;
    }
}
