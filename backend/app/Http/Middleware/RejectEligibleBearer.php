<?php

namespace App\Http\Middleware;

use App\Services\AccountEligibilityService;
use App\Services\PersistedBearerGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RejectEligibleBearer
{
    public function __construct(
        private readonly PersistedBearerGuard $guard,
        private readonly AccountEligibilityService $eligibility,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = ($this->guard)($request);
        if ($user !== null && $this->eligibility->allows($user)) {
            abort(403);
        }

        return $next($request);
    }
}
