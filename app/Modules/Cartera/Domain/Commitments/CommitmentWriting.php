<?php

namespace App\Modules\Cartera\Domain\Commitments;

use App\Modules\Core\Contracts\Data\Company;
use App\Modules\Core\Contracts\Enums\CompanyFeature;

/**
 * Who writes the payment commitments of a company (Part B, module 2, item 7),
 * by its feature advisor_writes_commitments: without it (SDC, where a single
 * advisor sells), the portfolio analyst or manager; with it (SGX), the
 * advisor of the client, from the Asesores module, so the collection team
 * only marks them fulfilled or broken (cartera.commitments.status).
 *
 * This mirrors the rule Core's CompromisoService enforces, from the same
 * feature of the same Company (callers get it from CurrentCompany::of()). The service stays
 * the authority; the screens use this to show only what it would accept.
 */
final class CommitmentWriting
{
    /**
     * Whether the collection team (the analyst or manager) writes the
     * commitments of the company.
     */
    public static function byCollector(Company $company): bool
    {
        return ! $company->has(CompanyFeature::AdvisorWritesCommitments);
    }
}
