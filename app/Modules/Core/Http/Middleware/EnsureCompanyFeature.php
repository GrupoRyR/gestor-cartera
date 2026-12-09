<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Contracts\CurrentCompany;
use App\Modules\Core\Contracts\Enums\CompanyFeature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware company.feature:<name> (a CompanyFeature value): answers
 * 404, as if the page did not exist, when no company in view
 * (CurrentCompany::scope(), so it follows the company switcher) has the
 * feature. Put it after auth: a guest has no company in view.
 */
final class EnsureCompanyFeature
{
    public const string ALIAS = 'company.feature';

    public function __construct(private readonly CurrentCompany $current) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless(CompanyFeature::from($feature)->inAny($this->current->scope()), Response::HTTP_NOT_FOUND);

        return $next($request);
    }
}
