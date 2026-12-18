<?php

namespace App\Modules\Cobro\Circularizacion;

use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Data\InvoicePayment;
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
     * the order given, without the items left at zero, and what each payment
     * line took off (client order, then invoice order, then payment order).
     * Nothing changes when $close is not a month's last day or the month has
     * no closing snapshot. One InvoicePayments call for all the clients.
     *
     * @param  array<int, array{code: string, items: list<Invoice>}>  $clients  By client id: the client code and its open items.
     * @return array{items: array<int, list<Invoice>>, paid: list<PaidInvoice>} Items by client id.
     */
    public function subtract(CompanyCode $company, CarbonImmutable $close, array $clients): array
    {
        $result = ['items' => array_map(fn (array $client): array => $client['items'], $clients), 'paid' => []];

        if ($close->day !== $close->daysInMonth) {
            return $result;
        }

        $numbers = [];

        foreach ($result['items'] as $open) {
            foreach ($open as $invoice) {
                if ($invoice->documentType === self::INVOICE_TYPE) {
                    $numbers[$invoice->documentNumber] = true;
                }
            }
        }

        if ($numbers === []) {
            return $result;
        }

        // Each invoice's payment lines, in the contract's order.
        $payments = [];

        foreach ($this->payments->appliedAfterClose($company, array_map('strval', array_keys($numbers)), $close->year, $close->month) as $payment) {
            $payments[self::key($payment->clientCode, $payment->invoiceNumber)][] = $payment;
        }

        if ($payments === []) {
            return $result;
        }

        foreach ($clients as $clientId => $client) {
            [$result['items'][$clientId], $paid] = self::apply($clientId, $client['code'], $client['items'], $payments);
            array_push($result['paid'], ...$paid);
        }

        return $result;
    }

    /**
     * @param  list<Invoice>  $open
     * @param  array<string, non-empty-list<InvoicePayment>>  $payments  By self::key().
     * @return array{list<Invoice>, list<PaidInvoice>}
     */
    private static function apply(int $clientId, string $clientCode, array $open, array $payments): array
    {
        // Indexes of each paid invoice's installments, oldest due date first.
        $installments = [];

        foreach ($open as $index => $invoice) {
            $key = self::key($clientCode, $invoice->documentNumber);

            if ($invoice->documentType === self::INVOICE_TYPE && isset($payments[$key])) {
                $installments[$key][] = $index;
            }
        }

        $balances = [];
        $paid = [];

        foreach ($installments as $key => $indexes) {
            usort($indexes, fn (int $a, int $b): int => [$open[$a]->dueAt->getTimestamp(), $a] <=> [$open[$b]->dueAt->getTimestamp(), $b]);

            // An installment that owes nothing (over-applied) stays as it is.
            $indexes = array_values(array_filter($indexes, fn (int $index): bool => self::cents($open[$index]->balance) > 0));
            $owed = array_sum(array_map(fn (int $index): int => self::cents($open[$index]->balance), $indexes));
            $left = 0;

            foreach ($payments[$key] as $payment) {
                $taken = min($owed - $left, self::cents($payment->appliedAmount));

                if ($taken > 0) {
                    $left += $taken;
                    $paid[] = new PaidInvoice($clientId, $clientCode, $payment->invoiceNumber, $payment->paymentNumber, $payment->line, $payment->paidOn, $taken);
                }
            }

            foreach ($indexes as $index) {
                $balance = self::cents($open[$index]->balance);
                $taken = min($left, $balance);
                $balances[$index] = $balance - $taken;
                $left -= $taken;
            }
        }

        $items = [];

        foreach ($open as $index => $invoice) {
            if (! isset($balances[$index])) {
                $items[] = $invoice;
            } elseif ($balances[$index] > 0) {
                $items[] = self::withBalance($invoice, $balances[$index]);
            }
        }

        return [$items, $paid];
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
