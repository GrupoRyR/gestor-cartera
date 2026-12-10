<?php

namespace App\Modules\Cobro\Console;

use App\Modules\Cobro\Application\Runs\RunDefinition;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Runs\RunDefinitions;
use App\Modules\Cobro\Infrastructure\Runs\WeeklyCollection;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Carbon\CarbonImmutable;

/**
 * cobro:cobro-semanal: starts the weekly collection of overdue invoices
 * (4.1) for each company of config cobro.weekly.companies (or of
 * --empresa; the scheduler runs one event per company). The slot is today
 * at the company's time (cobro.weekly.schedules, Bogotá), so the scheduled
 * run and any manual run of the same day are the same run.
 */
final class SendWeeklyCollectionCommand extends StartRunCommand
{
    /**
     * @var string
     */
    protected $signature = 'cobro:cobro-semanal {--empresa=* : Solo estas empresas (SGX, SDC)}';

    /**
     * @var string
     */
    protected $description = 'Envía a cada cliente con facturas vencidas el correo de cobro semanal';

    protected function definition(): RunDefinition
    {
        return app(RunDefinitions::class)->for(RunKind::Weekly);
    }

    protected function slot(CompanyCode $company, CarbonImmutable $now): CarbonImmutable
    {
        return WeeklyCollection::schedule($company)->slotOn($now->setTimezone(CobroServiceProvider::TIMEZONE));
    }
}
