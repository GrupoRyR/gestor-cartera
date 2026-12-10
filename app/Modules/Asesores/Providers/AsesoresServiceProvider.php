<?php

namespace App\Modules\Asesores\Providers;

use App\Models\User;
use App\Modules\Asesores\Application\Commitments\RemainingBalanceLink;
use App\Modules\Asesores\Http\Policies\ClientPolicy;
use App\Modules\Asesores\Http\Policies\CommitmentPolicy;
use App\Modules\Core\Contracts\AvisoService;
use App\Modules\Core\Contracts\CompromisoService;
use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Data\ClientDetail;
use App\Modules\Core\Contracts\Data\Commitment;
use App\Modules\Core\Contracts\Data\CommitmentQuery;
use App\Modules\Core\Contracts\Enums\CommitmentStatus;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Support\Modules\ModuleServiceProvider;
use App\Support\Navigation\NavItem;
use App\Support\Navigation\NavRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Asesores: sales advisor viewer: each advisor sees only their own portfolio
 * and payment commitments (docs/prompt-gestor-cartera.md, Part B, "Módulo 3
 * — Visualizador del asesor").
 *
 * The module owns no tables: clients, invoices, commitments and the log are
 * Core's, read and written only through the Core contracts, so the portfolio
 * scope (PortfolioScope) applies to every screen and export.
 *
 * Web routes: /asesores/*, named asesores.*.
 * API routes: /api/asesores/*, named asesores.api.*.
 * Owner: the "Asesores" session (phase 1).
 */
final class AsesoresServiceProvider extends ModuleServiceProvider
{
    /**
     * Prefix of the abilities the menu entries check: the permission, and a
     * company in view with the advisor portal. Soluciones y Derivados has
     * none, so with it alone the entries are gone and the routes answer 404
     * (company.feature:advisor_portal).
     */
    private const string MENU = 'menu:';

    /**
     * The permissions the menu entries check.
     */
    private const array MENU_PERMISSIONS = ['asesores.view', 'asesores.team'];

    protected function bootModule(): void
    {
        foreach (self::MENU_PERMISSIONS as $permission) {
            Gate::define(self::MENU.$permission, fn (User $user): bool => $user->can($permission)
                && ! CompanyFeature::AdvisorPortal->isOffIn($this->app->make(CurrentCompany::class)->scope()));
        }

        // The contract data objects are not Eloquent models, so the policies
        // are registered by hand.
        Gate::policy(ClientDetail::class, ClientPolicy::class);
        Gate::policy(Commitment::class, CommitmentPolicy::class);

        // The two Excel files and the account statement (audit S-10): 10 a
        // minute per user, counted together, so a script cannot pull a
        // portfolio in a loop and one advisor at the limit never blocks another.
        RateLimiter::for('asesores-exports', function (Request $request): Limit {
            $user = $request->user();

            return Limit::perMinute(10)->by($user === null ? 'ip:'.$request->ip() : 'user:'.$user->getAuthIdentifier());
        });

        // The notice Core sends when a commitment is partially paid opens the
        // client file. The kind is Core's, written out here (docs/arquitectura.md
        // §6.5) because modules do not import Core's internal classes.
        $this->app->make(AvisoService::class)->linkUsing('commitment.remaining', (new RemainingBalanceLink)(...));
    }

    /**
     * The first entry (order 10) is the home of advisors and sales managers:
     * Core sends each user to the first entry they may open. The labels are
     * short because the bottom bar of a phone fits four.
     */
    protected function navigation(NavRegistry $navigation): void
    {
        $group = __('asesores::comun.nav.grupo');

        $navigation->add(
            new NavItem(
                key: 'asesores.resumen',
                label: __('asesores::comun.nav.resumen'),
                route: 'asesores.inicio',
                icon: 'dashboard',
                permission: self::MENU.'asesores.view',
                group: $group,
                order: 10,
                mobile: true,
            ),
            new NavItem(
                key: 'asesores.clientes',
                label: __('asesores::comun.nav.clientes'),
                route: 'asesores.clientes.index',
                icon: 'users',
                permission: self::MENU.'asesores.view',
                group: $group,
                order: 20,
                mobile: true,
                activePattern: 'asesores.clientes.*',
            ),
            new NavItem(
                key: 'asesores.agenda',
                label: __('asesores::comun.nav.agenda'),
                route: 'asesores.agenda',
                icon: 'calendar',
                permission: self::MENU.'asesores.view',
                group: $group,
                order: 30,
                mobile: true,
                // Broken commitments are the ones that ask for a call today.
                badge: fn (): ?int => app(CompromisoService::class)
                    ->paginate(new CommitmentQuery(statuses: [CommitmentStatus::Broken]), 1)
                    ->total() ?: null,
            ),
            new NavItem(
                key: 'asesores.historico',
                label: __('asesores::comun.nav.historico'),
                route: 'asesores.historico',
                icon: 'history',
                permission: self::MENU.'asesores.view',
                group: $group,
                order: 40,
            ),
            new NavItem(
                key: 'asesores.equipo',
                label: __('asesores::comun.nav.equipo'),
                route: 'asesores.equipo.index',
                icon: 'company',
                permission: self::MENU.'asesores.team',
                group: $group,
                order: 50,
                mobile: true,
                activePattern: 'asesores.equipo.*',
            ),
        );
    }
}
