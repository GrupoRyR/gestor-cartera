<?php

namespace App\Modules\Cobro\Http\Controllers;

use App\Modules\Cobro\Domain\Runs\RunKind;
use App\Modules\Cobro\Http\Requests\ExcludeClientsRequest;
use App\Modules\Cobro\Infrastructure\Exclusions\ExclusionList;
use App\Modules\Cobro\Infrastructure\Persistence\Exclusion;
use App\Modules\Cobro\Providers\CobroServiceProvider;
use App\Modules\Core\Contracts\CarteraRepository;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Data\ClientQuery;
use App\Modules\Core\Contracts\Data\ClientSummary;
use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Support\Formatting\DateFormat;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The exclusion list screen (cobro.exclusiones.*):
 *
 * - GET /cobro/exclusiones: the clients of the user's scope with overdue
 *   balance (all of them with ?todos=1), searchable by name or NIT, each
 *   with a checkbox and the runs it is excluded from; and the exclusions,
 *   one row per client and run, filtered by run with ?envio=.
 * - POST /cobro/exclusiones: excludes the marked clients from the chosen
 *   run, or from both.
 * - POST /cobro/exclusiones/quitar: removes the marked exclusions.
 *
 * Clients come from CarteraRepository, so the scope rule applies: a client
 * the user cannot see is never excluded, and only exclusions of the
 * companies in CurrentCompany::scope() are listed or removed.
 */
final class ExclusionController
{
    public const int PER_PAGE = 25;

    public function __construct(
        private readonly CarteraRepository $cartera,
        private readonly CurrentCompany $currentCompany,
        private readonly ExclusionList $exclusions,
    ) {}

    public function index(Request $request): View
    {
        $search = trim($request->string('buscar')->toString());
        $all = $request->boolean('todos');
        $run = RunKind::tryFrom($request->string('envio')->toString());

        $clients = $this->cartera->paginateClients(new ClientQuery(
            search: $search === '' ? null : $search,
            onlyOverdue: ! $all,
            sort: 'overdue',
            direction: 'desc',
        ), self::PER_PAGE);

        /** @var list<ClientSummary> $items */
        $items = $clients->items();
        $excludedOnPage = Exclusion::query()
            ->whereIn('client_id', array_map(fn (ClientSummary $client): int => $client->id, $items))
            ->get()
            ->groupBy('client_id')
            ->map(fn (Collection $exclusions): array => self::states($exclusions));

        $excluded = Exclusion::query()
            ->with('creator')
            ->whereIn('company', $this->companyValues())
            ->when($run !== null, fn (Builder $query) => $query->where('run_kind', $run))
            ->orderBy('client_name')
            ->orderBy('run_kind', 'desc')
            ->orderBy('id')
            ->paginate(50, pageName: 'excluidos')
            ->withQueryString();

        return view('cobro::exclusiones.index', [
            'clients' => $clients,
            'excludedOnPage' => $excludedOnPage,
            'excluded' => $excluded,
            'search' => $search,
            'all' => $all,
            'run' => $run,
            'choices' => ExcludeClientsRequest::choices(),
            'isGroup' => $this->currentCompany->isGroup(),
            'today' => CarbonImmutable::now(CobroServiceProvider::TIMEZONE)->startOfDay(),
        ]);
    }

    public function store(ExcludeClientsRequest $request): RedirectResponse
    {
        $clients = [];

        foreach ($request->clientIds() as $id) {
            $client = $this->cartera->client($id);

            if ($client !== null) {
                $clients[] = $client->summary;
            }
        }

        if ($clients === []) {
            return back()->with('error', __('cobro::exclusiones.mensajes.sin_clientes'));
        }

        $count = $this->exclusions->exclude(
            $clients,
            $request->runs(),
            (string) $request->validated('motivo'),
            $request->expiresOn(),
            ((int) $request->user()?->getAuthIdentifier()) ?: null,
        );

        return back()->with('status', trans_choice('cobro::exclusiones.mensajes.excluidos', $count, ['total' => $count]));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate(
            ['exclusiones' => ['required', 'array', 'min:1', 'max:500'], 'exclusiones.*' => ['integer', 'min:1']],
            ['exclusiones.required' => __('cobro::exclusiones.validacion.marca_uno'), 'exclusiones.min' => __('cobro::exclusiones.validacion.marca_uno')],
            ['exclusiones' => __('cobro::exclusiones.validacion.exclusiones')],
        );

        $count = $this->exclusions->remove(
            array_values(array_map('intval', (array) $validated['exclusiones'])),
            array_map(fn (Company $company): CompanyCode => $company->code, $this->currentCompany->scope()),
        );

        return back()->with('status', trans_choice('cobro::exclusiones.mensajes.quitados', $count, ['total' => $count]));
    }

    /**
     * What the "En la lista" column says of a client's exclusions: one
     * text when it is excluded from every run until the same day, else
     * one per run.
     *
     * @param  Collection<int, Exclusion>  $exclusions
     * @return list<string>
     */
    private static function states(Collection $exclusions): array
    {
        $until = fn (Exclusion $exclusion): ?string => $exclusion->expires_on === null ? null : DateFormat::date($exclusion->expires_on);
        $state = fn (string $key, ?string $date): string => $date === null
            ? __("cobro::exclusiones.clientes.excluido.{$key}")
            : __("cobro::exclusiones.clientes.excluido.{$key}_hasta", ['fecha' => $date]);

        if ($exclusions->count() === count(RunKind::cases()) && $exclusions->map($until)->unique()->count() === 1) {
            return [$state(ExcludeClientsRequest::BOTH, $until($exclusions->first()))];
        }

        return $exclusions->sortByDesc(fn (Exclusion $exclusion): string => $exclusion->run_kind->value)
            ->map(fn (Exclusion $exclusion): string => $state($exclusion->run_kind->value, $until($exclusion)))
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function companyValues(): array
    {
        return array_map(fn (Company $company): string => $company->code->value, $this->currentCompany->scope());
    }
}
