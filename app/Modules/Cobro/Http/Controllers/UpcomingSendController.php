<?php

namespace App\Modules\Cobro\Http\Controllers;

use App\Modules\Cobro\Infrastructure\Runs\CannotChangeSlot;
use App\Modules\Cobro\Infrastructure\Runs\SlotCancellations;
use App\Modules\Cobro\Infrastructure\Runs\UpcomingSends;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Support\Formatting\DateFormat;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Próximos envíos» on /cobro/lotes (cobro.runs.cancel):
 *
 * - POST /cobro/lotes/proximos/cancelar (empresa, fecha "Y-m-d H:i" in
 *   Bogotá, motivo): cancels that weekly collection send;
 * - POST /cobro/lotes/proximos/reanudar (empresa, fecha): resumes it.
 *
 * Only a send UpcomingSends lists for a company in CurrentCompany::scope()
 * can change; anything else is a validation error on "fecha".
 */
final class UpcomingSendController
{
    public function __construct(
        private readonly CurrentCompany $currentCompany,
        private readonly UpcomingSends $upcoming,
        private readonly SlotCancellations $cancellations,
    ) {}

    public function cancel(Request $request): RedirectResponse
    {
        $request->validate(['motivo' => ['required', 'string', 'max:500']], [], ['motivo' => 'motivo']);
        [$company, $slot] = $this->send($request);

        try {
            $this->cancellations->cancel($company, $slot, $request->string('motivo')->toString(), (int) $request->user()?->getAuthIdentifier());
        } catch (CannotChangeSlot $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('cobro::proximos.mensajes.cancelado', self::names($company, $slot)));
    }

    public function resume(Request $request): RedirectResponse
    {
        [$company, $slot] = $this->send($request);

        try {
            $this->cancellations->resume($company, $slot);
        } catch (CannotChangeSlot $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('cobro::proximos.mensajes.reanudado', self::names($company, $slot)));
    }

    /**
     * The company and slot the request names, when it is an upcoming send
     * the user can see.
     *
     * @return array{CompanyCode, CarbonImmutable}
     *
     * @throws ValidationException
     */
    private function send(Request $request): array
    {
        $request->validate(['empresa' => ['required', 'string'], 'fecha' => ['required', 'string']]);
        $company = CompanyCode::tryFrom(mb_strtoupper($request->string('empresa')->toString()));
        $inScope = array_map(fn (Company $company): CompanyCode => $company->code, $this->currentCompany->scope());

        try {
            $requested = CarbonImmutable::createFromFormat('Y-m-d H:i', $request->string('fecha')->toString(), CobroServiceProvider::TIMEZONE);
        } catch (Throwable) {
            $requested = null;
        }

        $slot = $company !== null && $requested instanceof CarbonImmutable && in_array($company, $inScope, true)
            ? $this->upcoming->find($company, $requested, CarbonImmutable::now())
            : null;

        if ($company === null || $slot === null) {
            throw ValidationException::withMessages(['fecha' => __('cobro::proximos.errores.no_disponible')]);
        }

        return [$company, $slot];
    }

    /**
     * @return array{empresa: string, fecha: string}
     */
    private static function names(CompanyCode $company, CarbonImmutable $slot): array
    {
        return ['empresa' => $company->label(), 'fecha' => DateFormat::dateTime($slot)];
    }
}
