<?php

namespace App\Modules\Asesores\Application\Commitments;

use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Enums\CompanyFeature;

/**
 * The companies whose payment commitments advisors write from Asesores: the
 * company has the advisor portal and Core lets the advisor write them
 * (core.companies.<CODE>.features: advisor_portal and
 * advisor_writes_commitments; SGX, not SDC). Core's CompromisoService is the
 * authority; this only decides what the screens and links offer.
 */
final class AdvisorCommitments
{
    public static function in(Company $company): bool
    {
        return $company->has(CompanyFeature::AdvisorPortal)
            && $company->has(CompanyFeature::AdvisorWritesCommitments);
    }
}
