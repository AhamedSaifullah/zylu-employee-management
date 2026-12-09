<?php

namespace App\Http\Middleware;

use App\Support\AuthInput;
use App\Support\AuthRateCounter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use JsonException;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

class LimitPublicAuthAttempts
{
    public function __construct(private readonly AuthRateCounter $counter) {}

    public function handle(Request $request, Closure $next, string $operation): Response
    {
        if (! in_array($operation, ['login', 'registration'], true)) {
            throw new LogicException('Unknown rate admission operation.');
        }

        $key = [$operation, $request->ip()];
        if ($operation === 'login') {
            $key[] = $this->loginEmail($request);
        }

        $this->counter->admit(hash('sha256', serialize($key)));

        return $next($request);
    }

    private function loginEmail(Request $request): ?string
    {
        try {
            $body = AuthInput::decodeJson($request);
        } catch (JsonException) {
            return null;
        }

        $email = $body instanceof stdClass ? ($body->email ?? null) : null;
        if (! is_string($email) || mb_strlen(trim($email), 'UTF-8') > 150) {
            return null;
        }

        $email = AuthInput::normalizeEmail($email);

        return Validator::make(['email' => $email], ['email' => AuthInput::EMAIL_RULES])->passes()
            ? $email
            : null;
    }
}
