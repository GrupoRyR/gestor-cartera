<?php

use App\Modules\Cartera\Domain\Commitments\CommitmentWriting;
use App\Modules\Core\Contracts\Enums\CompanyCode;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use Tests\Fakes\Make;

it('lets the collector write commitments only in SDC', function (CompanyCode $company, bool $collectorWrites) {
    expect(CommitmentWriting::byCollector(Make::company($company)))->toBe($collectorWrites);
})->with([
    'SDC has a single advisor, so the analyst or manager writes' => [CompanyCode::SDC, true],
    'in SGX the advisor of the client writes' => [CompanyCode::SGX, false],
]);

it('leaves the commitments to the advisor only with advisor_portal and advisor_writes_commitments', function () {
    expect(CommitmentWriting::byCollector(Make::company(CompanyCode::SGX, features: [CompanyFeature::AdvisorPortal])))->toBeTrue()
        ->and(CommitmentWriting::byCollector(Make::company(CompanyCode::SDC, features: [CompanyFeature::AdvisorWritesCommitments])))->toBeTrue()
        ->and(CommitmentWriting::byCollector(Make::company(CompanyCode::SDC, features: [CompanyFeature::AdvisorPortal, CompanyFeature::AdvisorWritesCommitments])))->toBeFalse();
});
