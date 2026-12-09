<?php

namespace App\Modules\Core\Contracts\Enums;

use App\Modules\Core\Contracts\Data\Company;

/**
 * What a company uses of the app, from core.companies.<CODE>.features.
 * Segurex uses everything; Soluciones y Derivados has no payment supports,
 * advisor portal or commissions, and its portfolio team writes the payment
 * commitments.
 */
enum CompanyFeature: string
{
    /** Payment supports (Soportes). */
    case Soportes = 'soportes';

    /** Advisors see their own portfolio (Asesores). */
    case AdvisorPortal = 'advisor_portal';

    /** Commissions (Comisiones). */
    case Comisiones = 'comisiones';

    /** The client's advisor writes its payment commitments; otherwise the portfolio team does. */
    case AdvisorWritesCommitments = 'advisor_writes_commitments';

    /**
     * Whether any of $companies has this feature, e.g. the companies in view
     * (CurrentCompany::scope()).
     *
     * @param  list<Company>  $companies
     */
    public function inAny(array $companies): bool
    {
        foreach ($companies as $company) {
            if ($company->has($this)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $companies, e.g. the companies in view, all lack this feature:
     * true for SDC alone, false when one of them has it. A user who works in
     * no company (a module-only role, such as Comisiones' approver, given
     * from the console without companies) has an empty list, and the feature
     * is not off for them: they keep what they had.
     *
     * @param  list<Company>  $companies
     */
    public function isOffIn(array $companies): bool
    {
        return $companies !== [] && ! $this->inAny($companies);
    }
}
