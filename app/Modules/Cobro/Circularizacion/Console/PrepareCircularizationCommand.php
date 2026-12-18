<?php

namespace App\Modules\Cobro\Circularizacion\Console;

use App\Modules\Cobro\Circularizacion\CircularizationRun;
use App\Modules\Cobro\Circularizacion\ReadyNotice;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Runs\RunDefinitions;
use App\Modules\Cobro\Infrastructure\Runs\RunPlanner;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Support\Calendar\ColombianHolidays;
use App\Support\Formatting\DateFormat;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * cobro:circularizacion-lista: the scheduled side of the circularization,
 * which goes out only by the «Enviar circularización» button. It runs every
 * day (CobroServiceProvider::schedule). Each day it resolves, for each
 * company of cobro.circularizacion.companies, the notices of earlier
 * months: from the 1st the preview and the button belong to the new month.
 * From the month's business day, for each company whose run of the month
 * has not started, it rings the cartera managers (ReadyNotice) once the
 * closing snapshot of the month before arrived. It rings once a month per
 * company (a cache marker), never while the format is a draft, and sends
 * no mail; it resolves its own notice when the button sent the month
 * while it rang.
 */
final class PrepareCircularizationCommand extends Command
{
    /**
     * How long the "already rung" marker of a company and month lives:
     * longer than any month.
     */
    private const int MARKER_DAYS = 45;

    /**
     * @var string
     */
    protected $signature = 'cobro:circularizacion-lista
        {--empresa=* : Solo estas empresas (SGX, SDC)}';

    /**
     * @var string
     */
    protected $description = 'Avisa a cartera que la circularización del mes está lista para revisar y enviar con el botón';

    public function handle(RunDefinitions $definitions, RunPlanner $planner, ReadyNotice $notice, ColombianHolidays $holidays): int
    {
        $definition = $definitions->for(RunKind::Circularization);
        $slot = CircularizationRun::slotOf(CarbonImmutable::now(), $holidays);
        $close = CircularizationRun::closeBefore($slot);
        $only = array_map(fn (mixed $code): string => mb_strtoupper(trim((string) $code)), (array) $this->option('empresa'));
        $rings = $definition->sendsOnSchedule() && CobroServiceProvider::isCircularizationDue($holidays);

        foreach ($definition->companies() as $company) {
            if ($only !== [] && ! in_array($company->value, $only, true)) {
                continue;
            }

            // Every day: from the 1st the preview and the button belong to
            // this month, so an earlier month's notice can no longer be sent.
            $notice->resolveEarlier($company, $slot);

            if (! $rings || $planner->hasStarted($definition, $company, $slot)) {
                continue;
            }

            if ($definition->cutoffFor($company, $slot) === null) {
                $this->line(__('cobro::circularizacion.consola.lista_sin_cierre', ['empresa' => $company->label(), 'cierre' => DateFormat::date($close)]));
                Log::warning('Circularization not ready: the closing snapshot of the month has not arrived.', [
                    'company' => $company->value,
                    'close' => $close->toDateString(),
                ]);

                continue;
            }

            if (! $this->ring($notice, $company, $slot, $close)) {
                continue;
            }

            // The button may have sent the month between hasStarted() and
            // the notice; its resolve() then found nothing open to close.
            if ($planner->hasStarted($definition, $company, $slot)) {
                $notice->resolve($company, $slot);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Rings $company unless it was rung this month, and says whether it
     * rang now; the marker is set first so an overlapping run cannot ring
     * twice, and taken back when nobody was rung or the notice failed.
     */
    private function ring(ReadyNotice $notice, CompanyCode $company, CarbonImmutable $slot, CarbonImmutable $close): bool
    {
        $marker = 'cobro:'.ReadyNotice::key($company, $slot);

        if (! Cache::add($marker, true, now()->addDays(self::MARKER_DAYS))) {
            return false;
        }

        try {
            $sent = $notice->send($company, $slot, $close);
        } catch (Throwable $exception) {
            Cache::forget($marker);

            throw $exception;
        }

        if (! $sent) {
            Cache::forget($marker);
            $this->warn(__('cobro::circularizacion.consola.lista_sin_destinatarios', ['empresa' => $company->label()]));
            Log::warning('Circularization ready, but no cartera manager is assigned to the company.', ['company' => $company->value]);

            return false;
        }

        $this->info(__('cobro::circularizacion.consola.lista', ['empresa' => $company->label()]));

        return true;
    }
}
