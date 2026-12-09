<?php

namespace App\Modules\Core\Contracts\Data;

use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\CompanyFeature;

/**
 * A company of the group, with the parameters other modules need.
 */
final readonly class Company
{
    /**
     * @param  string  $name  Display name, e.g. "Segurex Latam".
     * @param  int  $graceDays  Days after an invoice's due date before it counts as
     *                          overdue for the client's status (ClientStatus::Overdue).
     *                          Core keeps it as a parameter; defaults are 15 for SGX and
     *                          5 for SDC. Aging buckets ignore it (see AgingBuckets).
     * @param  BrandPalette  $palette  The company's brand colors.
     * @param  list<CompanyFeature>  $features  What the company uses of the app
     *                                          (core.companies.<CODE>.features):
     *                                          every feature in SGX, none in SDC.
     */
    public function __construct(
        public CompanyCode $code,
        public string $name,
        public int $graceDays,
        public BrandPalette $palette,
        public array $features = [],
    ) {}

    public function has(CompanyFeature $feature): bool
    {
        return in_array($feature, $this->features, true);
    }
}
