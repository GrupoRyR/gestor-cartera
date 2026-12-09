<?php

namespace App\Modules\Cobro\Http\Controllers;

use App\Modules\Cobro\Circularizacion\ManualBlocker;
use App\Modules\Cobro\Circularizacion\ManualCircularization;
use App\Modules\Cobro\Domain\Runs\ItemStatus;
use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Infrastructure\Persistence\RunItem;
use App\Modules\Cobro\Infrastructure\Runs\RunDefinitions;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * POST /cobro/circularizacion/{empresa}/enviar-ahora
 * (cobro.circularizacion.enviar-ahora, cobro.manage): starts the company's
 * circularization of the month at once (ManualCircularization), back to the
 * preview with the result or the reason it did not send. Only companies of
 * the circularization the user may choose are served.
 */
final class CircularizationSendNowController
{
    public function __invoke(Request $request, string $empresa, ManualCircularization $manual, RunDefinitions $definitions, CurrentCompany $currentCompany): RedirectResponse
    {
        $company = $this->company($empresa, $definitions, $currentCompany) ?? abort(404);
        // Only the blockers: start() plans the run, once.
        $check = $manual->check($company->code, countPending: false);
        $preview = redirect()->route(RunKind::Circularization->route('show'), ['empresa' => $company->code->value]);

        try {
            $run = $manual->start($check, (int) $request->user()?->getAuthIdentifier());
        } catch (Throwable $e) {
            report($e);

            // A failure in the run's transaction (the audit included) saves
            // nothing; one after the commit leaves the run saved, maybe with
            // part of its mails queued.
            $saved = $manual->check($company->code, countPending: false)->blocker === ManualBlocker::Started;

            return $preview->with('error', $saved
                ? __('cobro::envios.ahora.fallo_en_cola', ['empresa' => $company->code->label()])
                : __('cobro::envios.ahora.fallo'));
        }

        if ($run === null) {
            // Blocked, or another request started it a moment ago.
            return $preview->with('error', ($check->canSend() ? $check->blockedBy(ManualBlocker::Started) : $check)->reason());
        }

        $queued = RunItem::query()->where('run_id', $run->id)
            ->whereNotIn('status', [ItemStatus::NoEmail, ItemStatus::Excluded])
            ->count();

        return $preview->with('status', trans_choice('cobro::envios.ahora.en_cola', $queued, ['empresa' => $company->code->label(), 'total' => $queued]));
    }

    /**
     * The company of $code, when it has the circularization and the user may
     * choose it.
     */
    private function company(string $code, RunDefinitions $definitions, CurrentCompany $currentCompany): ?Company
    {
        $wanted = CompanyCode::tryFrom(mb_strtoupper(trim($code)));

        if ($wanted === null || ! in_array($wanted, $definitions->for(RunKind::Circularization)->companies(), true)) {
            return null;
        }

        foreach ($currentCompany->available() as $company) {
            if ($company->code === $wanted) {
                return $company;
            }
        }

        return null;
    }
}
