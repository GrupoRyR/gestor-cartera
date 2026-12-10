<?php

namespace App\Modules\Core\Application\Commitments;

use App\Models\User;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Modules\Core\Contracts\Enums\Role;
use App\Modules\Core\Infrastructure\Companies\CompanyCatalog;
use App\Modules\Core\Infrastructure\Persistence\AdvisorRecord;
use App\Modules\Core\Infrastructure\Persistence\ClientRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who writes the commitments of a client, by company (docs/arquitectura.md
 * §6.5; Part B, module 2, item 7). The company features advisor_portal and
 * advisor_writes_commitments decide (config core.companies.<CODE>.features).
 *
 * Writing (create, edit, cancel; authorize()):
 *
 * - with both features (SGX): the client's advisor, that is, a user with the
 *   asesor role linked to the SAP advisor (same company and code) the
 *   client has now;
 * - otherwise (SDC): the portfolio analyst or manager (analista_cartera,
 *   gerente_cartera).
 *
 * Changing the status (fulfil, partially pay, break; authorizeStatus()):
 * the writer, and in both companies the portfolio analyst and manager, who
 * follow up on every commitment.
 *
 * Nobody else writes, not even an admin, a sales manager or the superadmin
 * (separation of duties). The caller checks first that the client is
 * within the user's reach, so an advisor never learns that another
 * advisor's client exists.
 */
final readonly class CommitmentWriteRule
{
    public function __construct(private CompanyCatalog $companies) {}

    /**
     * The user, when they may write the commitments of $client.
     *
     * @throws AuthorizationException
     */
    public function authorize(?Authenticatable $user, ClientRecord $client): User
    {
        if ($user instanceof User && $this->allows($user, $client)) {
            return $user;
        }

        throw new AuthorizationException($this->advisorWrites($client->company)
            ? 'Only the advisor of the client writes its commitments.'
            : 'Only the portfolio analyst or manager writes these commitments.');
    }

    /**
     * The user, when they may mark the commitments of $client fulfilled or
     * broken.
     *
     * @throws AuthorizationException
     */
    public function authorizeStatus(?Authenticatable $user, ClientRecord $client): User
    {
        if ($user instanceof User && $this->allowsStatus($user, $client)) {
            return $user;
        }

        throw new AuthorizationException($this->advisorWrites($client->company)
            ? 'Only the advisor of the client and the portfolio team change the status of its commitments.'
            : 'Only the portfolio team changes the status of these commitments.');
    }

    public function allowsStatus(User $user, ClientRecord $client): bool
    {
        return $user->hasAnyRole([Role::PortfolioAnalyst->value, Role::PortfolioManager->value])
            || $this->allows($user, $client);
    }

    public function allows(User $user, ClientRecord $client): bool
    {
        $roles = $user->getRoleNames()->all();

        if (! $this->advisorWrites($client->company)) {
            return in_array(Role::PortfolioAnalyst->value, $roles, true)
                || in_array(Role::PortfolioManager->value, $roles, true);
        }

        return in_array(Role::SalesAdvisor->value, $roles, true)
            && $client->advisor_code !== null
            && AdvisorRecord::linkedTo($user)
                ->where('company', $client->company)
                ->where('code', $client->advisor_code)
                ->exists();
    }

    /**
     * Whether the client's advisor writes the commitments of $company (SGX);
     * otherwise the portfolio analyst or manager does (SDC). It takes both
     * advisor_portal and advisor_writes_commitments: without the portal the
     * advisor sees no client there (PortfolioScope), so nobody could write.
     */
    public function advisorWrites(CompanyCode $company): bool
    {
        $features = $this->companies->get($company);

        return $features->has(CompanyFeature::AdvisorPortal)
            && $features->has(CompanyFeature::AdvisorWritesCommitments);
    }
}
