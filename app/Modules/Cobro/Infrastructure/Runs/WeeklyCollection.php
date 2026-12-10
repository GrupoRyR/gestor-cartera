<?php

namespace App\Modules\Cobro\Infrastructure\Runs;

use App\Modules\Cobro\Application\Runs\RunDefinition;
use App\Modules\Cobro\Domain\Copies\CopyRecipients;
use App\Modules\Cobro\Domain\Runs\Candidate;
use App\Modules\Cobro\Domain\Runs\NoticeData;
use App\Modules\Cobro\Domain\Runs\RenderedMail;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Domain\Runs\WeeklySchedule;
use App\Modules\Cobro\Infrastructure\Copies\CopyStore;
use App\Modules\Cobro\Infrastructure\Mail\NoticeRenderer;
use App\Modules\Cobro\Infrastructure\Templates\TemplateStore;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\CarteraRepository;
use App\Modules\Core\Contracts\Data\Advisor;
use App\Modules\Core\Contracts\Data\ClientQuery;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Data\Invoice;
use App\Modules\Core\Contracts\Enums\ClientStatus;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;

/**
 * 4.1: on each company's days and time (config cobro.weekly.schedules:
 * Segurex on Tuesdays and Fridays, Derivados on Tuesdays and Thursdays,
 * at 17:00), each client with overdue invoices (daysOverdue > 0 in the
 * latest snapshot) gets the statement of its open invoices, the overdue
 * ones highlighted, with the company's editable template. The run's
 * amount and invoice count are the overdue ones. The mail copies (Cc) the
 * company's CopyStore recipients; a test send copies nobody.
 *
 * A client in legal collection (ClientStatus::Legal) is never mailed: it
 * stays in the run as excluded, with the reason, like the exclusion list.
 */
final class WeeklyCollection implements RunDefinition
{
    public function __construct(
        private readonly CarteraRepository $cartera,
        private readonly TemplateStore $templates,
        private readonly NoticeRenderer $renderer,
        private readonly CopyStore $copies,
    ) {}

    public function kind(): RunKind
    {
        return RunKind::Weekly;
    }

    public function companies(): array
    {
        return self::configuredCompanies();
    }

    /**
     * The companies of config cobro.weekly.companies, in CompanyCode order
     * (companies() without an instance, for the scheduler).
     *
     * @return list<CompanyCode>
     */
    public static function configuredCompanies(): array
    {
        $configured = array_map('strval', (array) config('cobro.weekly.companies', []));

        return array_values(array_filter(CompanyCode::cases(), fn (CompanyCode $company): bool => in_array($company->value, $configured, true)));
    }

    /**
     * When $company's weekly collection runs (config
     * cobro.weekly.schedules.<CODE>); Segurex's days or time when the
     * company has none, and Tuesdays and Fridays at 17:00 when Segurex has
     * none either, so an empty list never reaches the scheduler.
     */
    public static function schedule(CompanyCode $company): WeeklySchedule
    {
        $segurex = (array) config('cobro.weekly.schedules.SGX', []);
        $own = (array) config("cobro.weekly.schedules.{$company->value}", []);
        $days = self::days($own) ?: self::days($segurex) ?: [2, 5];

        return new WeeklySchedule($days, (string) ($own['time'] ?? $segurex['time'] ?? '17:00'));
    }

    /**
     * @param  array<mixed>  $schedule
     * @return list<int>
     */
    private static function days(array $schedule): array
    {
        return array_values(array_map('intval', (array) ($schedule['days'] ?? [])));
    }

    public function sendsOnSchedule(): bool
    {
        return true;
    }

    public function nextRunAt(CompanyCode $company, CarbonImmutable $now): CarbonImmutable
    {
        return self::schedule($company)->next($now->setTimezone(CobroServiceProvider::TIMEZONE));
    }

    /**
     * The weekly collection always reads the latest load.
     */
    public function cutoffFor(CompanyCode $company, CarbonImmutable $runAt): ?CarbonImmutable
    {
        return null;
    }

    public function candidates(CompanyCode $company, ?CarbonImmutable $cutoff = null): iterable
    {
        $cartera = $this->cartera->asSystem();
        $copies = $this->copies->for($company);

        foreach ($cartera->allClients(new ClientQuery(companies: [$company], onlyOverdue: true)) as $client) {
            $invoices = self::overdue($cartera->openInvoices($client->id));

            if ($invoices === []) {
                continue;
            }

            $detail = $cartera->client($client->id);
            $emails = $detail?->emails() ?? [];

            yield new Candidate(
                $client,
                $emails,
                array_sum(array_map(fn (Invoice $invoice): float => $invoice->balance, $invoices)),
                count($invoices),
                CopyRecipients::resolve($copies, self::advisorEmail($client->advisor), $detail?->group, $emails),
                $client->status === ClientStatus::Legal ? __('cobro::envios.excluido_juridico') : null,
            );
        }
    }

    /**
     * Every open item of the client, credit notes included so the total is
     * what the client owes (the overdue invoices are highlighted in the
     * mail), when at least one invoice is overdue.
     */
    public function notice(int $clientId, ?CarbonImmutable $cutoff = null): ?NoticeData
    {
        $cartera = $this->cartera->asSystem();
        $client = $cartera->client($clientId);
        $open = $client === null ? [] : array_values(array_filter(
            $cartera->openInvoices($clientId),
            fn (Invoice $invoice): bool => abs($invoice->balance) >= 0.005,
        ));

        if ($client === null || self::overdue($open) === []) {
            return null;
        }

        $summary = $client->summary;
        $advisorNames = $summary->advisor === null ? [] : [$summary->advisor->code => $summary->advisor->name];
        $others = array_diff(array_filter(array_map(fn (Invoice $invoice): ?int => $invoice->advisorCode, $open)), array_keys($advisorNames));

        // The advisor list is read only when an invoice belongs to another
        // advisor than the client's.
        if ($others !== []) {
            foreach ($cartera->advisors() as $advisor) {
                if ($advisor->company === $summary->company) {
                    $advisorNames[$advisor->code] ??= $advisor->name;
                }
            }
        }

        return new NoticeData(
            clientName: $summary->name,
            taxId: $summary->taxId,
            invoices: $open,
            cutoffDate: $cartera->totals(new ClientQuery(companies: [$summary->company]))->cutoffDate,
            clientCode: $summary->code,
            group: $client->group,
            paymentTerms: $client->paymentTerms,
            advisorNames: $advisorNames,
            advisorCode: $summary->advisor?->code,
            advisorEmail: self::advisorEmail($summary->advisor),
        );
    }

    /**
     * The mail with its carbon copies; a test send goes to the user only,
     * so it copies nobody.
     */
    public function render(Company $company, NoticeData $notice, bool $test = false): RenderedMail
    {
        $mail = $this->renderer->render(
            'cobro::correos.cobro-semanal',
            $company,
            $notice,
            $this->templates->for($company->code, RunKind::Weekly),
            test: $test,
        );

        if ($test) {
            return $mail;
        }

        return $mail->withCc(CopyRecipients::resolve($this->copies->for($company->code), $notice->advisorEmail, $notice->group));
    }

    /**
     * The e-mail the advisor is copied at: none when SAP lists the advisor
     * as inactive (someone who left the company).
     */
    private static function advisorEmail(?Advisor $advisor): ?string
    {
        return $advisor !== null && $advisor->active ? $advisor->email : null;
    }

    /**
     * @param  list<Invoice>  $invoices
     * @return list<Invoice>
     */
    private static function overdue(array $invoices): array
    {
        return array_values(array_filter($invoices, NoticeData::isOverdue(...)));
    }
}
