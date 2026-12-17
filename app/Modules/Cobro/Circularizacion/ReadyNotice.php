<?php

namespace App\Modules\Cobro\Circularizacion;

use App\Models\User;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\AvisoService;
use App\Modules\Core\Contracts\Data\Aviso;
use App\Modules\Core\Contracts\Data\Notice;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Support\Formatting\DateFormat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Throwable;

/**
 * The bell notice «the circularization of the month is ready to review»
 * (cobro:circularizacion-lista). It goes to the active users with
 * cobro.manage assigned to the company, opens the company's preview, and
 * is resolved when the «Enviar circularización» button starts the run of
 * that month (ManualCircularization::start) or the emergency console
 * command sends it. Superadmins (IT, every company without assignments)
 * are not rung.
 */
final class ReadyNotice
{
    public const string KIND = 'cobro.circularizacion';

    /**
     * How many months back a new month's notice closes the ones never sent.
     */
    private const int EARLIER_MONTHS = 12;

    public function __construct(private readonly AvisoService $avisos) {}

    /**
     * Groups the notice of $company for the month of $slot, e.g.
     * cobro.circularizacion.SGX.2026-12.
     */
    public static function key(CompanyCode $company, CarbonImmutable $slot): string
    {
        return self::KIND.'.'.$company->value.'.'.$slot->setTimezone(CobroServiceProvider::TIMEZONE)->format('Y-m');
    }

    /**
     * Rings the cartera managers of $company; false when nobody would
     * receive it.
     */
    public function send(CompanyCode $company, CarbonImmutable $slot, CarbonImmutable $close): bool
    {
        $recipients = self::recipients($company);

        if ($recipients === []) {
            return false;
        }

        $this->avisos->send(new Aviso(
            recipients: $recipients,
            kind: self::KIND,
            title: __('cobro::circularizacion.aviso.titulo', ['empresa' => $company->label(), 'cierre' => DateFormat::date($close)]),
            body: __('cobro::circularizacion.aviso.detalle'),
            company: $company->value,
            key: self::key($company, $slot),
        ));

        return true;
    }

    /**
     * Resolves the notice of $company for the month of $slot, once its run
     * started. Bookkeeping only: a failure is reported, never thrown, so it
     * cannot undo or hide a send.
     */
    public function resolve(CompanyCode $company, CarbonImmutable $slot): void
    {
        try {
            $this->avisos->resolve(self::key($company, $slot));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Resolves the notices of $company for the months before the month of
     * $slot (up to a year back): once a new month is ready, an earlier one
     * that was never sent can no longer go out from the app.
     */
    public function resolveEarlier(CompanyCode $company, CarbonImmutable $slot): void
    {
        $month = $slot->setTimezone(CobroServiceProvider::TIMEZONE)->startOfMonth();

        for ($back = 1; $back <= self::EARLIER_MONTHS; $back++) {
            $this->resolve($company, $month->subMonthsNoOverflow($back));
        }
    }

    /**
     * Where the notice leads: the preview of its company, for a user who
     * may see it.
     */
    public static function link(Notice $notice): ?string
    {
        $user = auth()->user();

        if ($user === null || ! $user->can('cobro.view') || $notice->company === null) {
            return null;
        }

        return route('cobro.circularizacion.show', ['empresa' => $notice->company]);
    }

    /**
     * The active users with cobro.manage assigned to $company, by id.
     *
     * @return list<int>
     */
    private static function recipients(CompanyCode $company): array
    {
        /** @var list<int> */
        return User::permission('cobro.manage')
            ->where('is_active', true)
            // The companies relation is Core's (resolveRelationUsing), unknown
            // to static analysis, so the assignment is read from its pivot.
            ->whereIn('users.id', fn (QueryBuilder $assigned) => $assigned->select('user_id')->from('company_user')->where('company', $company->value))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
