<?php

namespace Tests\Modules\Core\Support;

use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use App\Modules\Core\Infrastructure\Companies\CompanyCatalog;

/**
 * Turns a per-company feature on or off (core.companies.<CODE>.features) for
 * one test, and makes the catalog read it again.
 */
final class CompanyFeatures
{
    public static function turn(CompanyCode $company, CompanyFeature $feature, bool $on): void
    {
        config(["core.companies.{$company->value}.features.{$feature->value}" => $on]);
        app(CompanyCatalog::class)->refresh();
    }

    /**
     * Soluciones y Derivados with the advisor portal, so its advisors and
     * sales managers see their clients, while its commitments stay with
     * the portfolio team (advisor_writes_commitments off).
     */
    public static function openSdcAdvisorPortal(): void
    {
        self::turn(CompanyCode::SDC, CompanyFeature::AdvisorPortal, true);
    }
}
