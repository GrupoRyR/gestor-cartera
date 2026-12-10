<?php

namespace App\Modules\Cobro\Console;

use App\Modules\Cobro\Application\Runs\RunDefinition;
use App\Modules\Cobro\Domain\Runs\ItemStatus;
use App\Modules\Cobro\Infrastructure\Persistence\RunItem;
use App\Modules\Cobro\Infrastructure\Runs\RunPlanner;
use App\Modules\Cobro\Infrastructure\Runs\SlotCancellations;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Support\Formatting\DateFormat;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Shared body of the commands that start a run (cobro:cobro-semanal and
 * cobro:circularizacion): for each company of the definition (or of
 * --empresa), saves the run of the current schedule slot and queues its
 * mails. Running it again for the same slot does nothing (and logs the
 * skip), so a manual run after the scheduled one, or the scheduled one
 * after «Enviar circularización ahora», never mails a client twice. A
 * slot cancelled in «Próximos envíos» (SlotCancellations) is skipped too.
 */
abstract class StartRunCommand extends Command
{
    abstract protected function definition(): RunDefinition;

    /**
     * The slot the run of $company belongs to; one run per company and slot.
     */
    abstract protected function slot(CompanyCode $company, CarbonImmutable $now): CarbonImmutable;

    /**
     * Whether to send a definition whose format is still a draft (only a
     * command that offers the option says yes).
     */
    protected function sendDraft(): bool
    {
        return false;
    }

    /**
     * The snapshot the run of $company at $slot reads; null = the latest
     * load.
     */
    protected function cutoff(RunDefinition $definition, CompanyCode $company, CarbonImmutable $slot): ?CarbonImmutable
    {
        return $definition->cutoffFor($company, $slot);
    }

    public function handle(RunPlanner $planner): int
    {
        $definition = $this->definition();
        $kind = $definition->kind();

        if (! $definition->sendsOnSchedule() && ! $this->sendDraft()) {
            $this->warn(__('cobro::envios.consola.borrador', ['tipo' => $kind->label()]));

            return self::SUCCESS;
        }

        $companies = $this->companies($definition);

        if ($companies === null) {
            return self::FAILURE;
        }

        $now = CarbonImmutable::now();
        $cancellations = app(SlotCancellations::class);

        foreach ($companies as $company) {
            $slot = $this->slot($company, $now);
            $name = ['empresa' => $company->label(), 'tipo' => $kind->label()];
            $cancellation = $cancellations->find($kind, $company, $slot);

            if ($cancellation !== null) {
                $local = $slot->setTimezone(CobroServiceProvider::TIMEZONE);
                $this->warn(__('cobro::envios.consola.cancelado', $name + ['fecha' => DateFormat::date($local).' '.$local->format('H:i'), 'motivo' => $cancellation->reason]));
                Log::info('Cobro run skipped: the slot was cancelled.', [
                    'company' => $company->value,
                    'kind' => $kind->value,
                    'slot' => $local->format('Y-m-d H:i'),
                    'cancellation' => $cancellation->id,
                ]);

                continue;
            }

            $run = $planner->start($definition, $company, $slot, cutoff: $this->cutoff($definition, $company, $slot));

            if ($run === null) {
                $this->info(__('cobro::envios.consola.ya_existe', $name));
                Log::info('Cobro run skipped: the run of this slot already exists.', [
                    'company' => $company->value,
                    'kind' => $kind->value,
                    'slot' => $slot->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m-d H:i'),
                ]);

                continue;
            }

            $counts = RunItem::query()->where('run_id', $run->id)
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');
            $withoutEmail = (int) ($counts[ItemStatus::NoEmail->value] ?? 0);
            $excluded = (int) ($counts[ItemStatus::Excluded->value] ?? 0);

            $this->info(__('cobro::envios.consola.iniciado', $name + [
                'en_cola' => (int) $counts->sum() - $withoutEmail - $excluded,
                'sin_correo' => $withoutEmail,
                'excluidos' => $excluded,
            ]));
        }

        return self::SUCCESS;
    }

    /**
     * The companies to run: the definition's, narrowed by --empresa; null
     * (after printing the error) when --empresa names another company.
     *
     * @return list<CompanyCode>|null
     */
    private function companies(RunDefinition $definition): ?array
    {
        /** @var list<string> $requested */
        $requested = array_map(fn (mixed $code): string => mb_strtoupper(trim((string) $code)), (array) $this->option('empresa'));
        $available = $definition->companies();

        if ($requested === []) {
            return $available;
        }

        $selected = [];

        foreach ($requested as $code) {
            $company = CompanyCode::tryFrom($code);

            if ($company === null || ! in_array($company, $available, true)) {
                $this->error(__('cobro::envios.consola.empresa_invalida', [
                    'empresa' => $code,
                    'validas' => implode(', ', array_map(fn (CompanyCode $valid): string => $valid->value, $available)),
                ]));

                return null;
            }

            $selected[] = $company;
        }

        return array_values(array_unique($selected, SORT_REGULAR));
    }
}
