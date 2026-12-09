<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\Request;
use Laravel\Sanctum\Guard;
use Laravel\Sanctum\PersonalAccessToken;

class PersistedBearerGuard extends Guard
{
    public function __construct(Factory $auth)
    {
        parent::__construct($auth, config('sanctum.expiration'), 'users', false);
    }

    public function __invoke(Request $request): ?User
    {
        $headers = $request->headers->all('authorization');
        if (count($headers) !== 1 || ! preg_match('/\ABearer [^\s,]+\z/i', $headers[0])) {
            return null;
        }

        $user = parent::__invoke($request);

        if (! $user instanceof User || ! $user->currentAccessToken() instanceof PersonalAccessToken
            || ! $user->currentAccessToken()->exists) {
            return null;
        }

        return $user;
    }

    protected function isValidAccessToken($accessToken): bool
    {
        // Reject unknown morph types before Sanctum resolves their model class.
        return $accessToken instanceof PersonalAccessToken
            && $accessToken->tokenable_type === (new User)->getMorphClass()
            && parent::isValidAccessToken($accessToken)
            && ($accessToken->expires_at === null || $accessToken->expires_at->isFuture());
    }
}
