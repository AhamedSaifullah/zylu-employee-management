<?php

namespace App\Http\Middleware;

use App\Services\AccountEligibilityService;
use App\Services\PersistedBearerGuard;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireEligibleBearer
{
    public function __construct(
        private readonly PersistedBearerGuard $guard,
        private readonly AccountEligibilityService $eligibility,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = ($this->guard)($request);
        if ($user === null || ! $this->eligibility->allows($user)) {
            throw new AuthenticationException;
        }

        Auth::guard('sanctum')->setUser($user);
        Auth::shouldUse('sanctum');
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
