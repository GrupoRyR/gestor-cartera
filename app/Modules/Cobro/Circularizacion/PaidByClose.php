<?php

namespace App\Modules\Cobro\Circularizacion;

use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\InvoicePayments;
use Carbon\CarbonImmutable;

/**
 * Takes off the circularization's open items the SAP payments made by the
 * close that SAP created after the closing snapshot
 * (InvoicePayments::appliedAfterClose): a client who paid on the last day
 * of the month must not get those invoices in its statement.
 *
 * Only SAP invoices (document type 13) are touched; credit notes and other
 * documents stay as they are. A payment counts for an invoice when both its
 * invoice number and its client code match, since two series can repeat a
 * number. The payments of an invoice are added up in integer cents and
 * taken off its installments (same document number), oldest due date first:
 * an installment left at zero leaves the statement, a partly paid one shows
 * the rest. A balance never goes below zero and an overpayment is not
 * carried to another invoice.
 *
 * The cartera is in local currency only (see the README); when it brings a
 * currency, foreign-currency invoices must be left untouched here.
 */
final readonly class PaidByClose
{
    /** SAP document type of an invoice (TransType 13; 14 is a credit note). */
    public const string INVOICE_TYPE = '13';

    public function __construct(private InvoicePayments $payments) {}

    /**
     * The open items of each client after the payments made by $close, in
     * the order given, without the items left at zero. Nothing changes when
     * $close is not a month's last day or the month has no closing
     * snapshot. One InvoicePayments call for all the clients.
     *
     * @param  array<int, array{code: string, items: list<Invoice>}>  $clients  By client id: the client code and its open items.
     * @return array<int, list<Invoice>> By client id.
     */
    public function subtract(CompanyCode $company, CarbonImmutable $close, array $clients): array
    {
        $items = array_map(fn (array $client): array => $client['items'], $clients);

        if ($close->day !== $close->daysInMonth) {
            return $items;
        }

        $numbers = [];

        foreach ($items as $open) {
            foreach ($open as $invoice) {
                if ($invoice->documentType === self::INVOICE_TYPE) {
                    $numbers[$invoice->documentNumber] = true;
                }
            }
        }

        if ($numbers === []) {
            return $items;
        }

        $paid = [];

        foreach ($this->payments->appliedAfterClose($company, array_map('strval', array_keys($numbers)), $close->year, $close->month) as $payment) {
            $key = self::key($payment->clientCode, $payment->invoiceNumber);
            $paid[$key] = ($paid[$key] ?? 0) + self::cents($payment->appliedAmount);
        }

        if ($paid === []) {
            return $items;
        }

        foreach ($clients as $clientId => $client) {
            $items[$clientId] = self::apply($client['code'], $client['items'], $paid);
        }

        return $items;
    }

    /**
     * @param  list<Invoice>  $open
     * @param  array<string, int>  $paid  Cents paid, by self::key().
     * @return list<Invoice>
     */
    private static function apply(string $clientCode, array $open, array $paid): array
    {
        // Indexes of each paid invoice's installments, oldest due date first.
        $installments = [];

        foreach ($open as $index => $invoice) {
            $key = self::key($clientCode, $invoice->documentNumber);

            if ($invoice->documentType === self::INVOICE_TYPE && isset($paid[$key])) {
                $installments[$key][] = $index;
            }
        }

        $balances = [];

        foreach ($installments as $key => $indexes) {
            usort($indexes, fn (int $a, int $b): int => [$open[$a]->dueAt->getTimestamp(), $a] <=> [$open[$b]->dueAt->getTimestamp(), $b]);
            $left = $paid[$key];

            foreach ($indexes as $index) {
                $balance = self::cents($open[$index]->balance);

                // An installment that owes nothing (over-applied) stays as it is.
                if ($balance <= 0) {
                    continue;
                }

                $taken = min($left, $balance);
                $balances[$index] = $balance - $taken;
                $left -= $taken;
            }
        }

        $result = [];

        foreach ($open as $index => $invoice) {
            if (! isset($balances[$index])) {
                $result[] = $invoice;
            } elseif ($balances[$index] > 0) {
                $result[] = self::withBalance($invoice, $balances[$index]);
            }
        }

        return $result;
    }

    private static function withBalance(Invoice $invoice, int $cents): Invoice
    {
        $balance = $cents / 100;

        if (self::cents($invoice->balance) === $cents) {
            return $invoice;
        }

        return new Invoice(
            id: $invoice->id,
            company: $invoice->company,
            clientId: $invoice->clientId,
            documentNumber: $invoice->documentNumber,
            documentType: $invoice->documentType,
            issuedAt: $invoice->issuedAt,
            dueAt: $invoice->dueAt,
            amount: $invoice->amount,
            balance: $balance,
            daysOverdue: $invoice->daysOverdue,
            advisorCode: $invoice->advisorCode,
            amountBeforeTax: $invoice->amountBeforeTax,
            // The payments carry no amount before tax.
            balanceBeforeTax: null,
        );
    }

    private static function key(string $clientCode, string $invoiceNumber): string
    {
        return $clientCode."\0".$invoiceNumber;
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
