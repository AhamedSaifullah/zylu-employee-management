<?php

namespace App\Http\Middleware;

use App\Support\AuthInput;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;
use stdClass;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

class RequireJsonObject
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $payload = AuthInput::decodeJson($request);
        } catch (JsonException) {
            abort(400, 'Malformed JSON request body.');
        }

        if (! $payload instanceof stdClass) {
            throw ValidationException::withMessages(['body' => 'The request body must be a JSON object.']);
        }

        $request->setJson(new InputBag(get_object_vars($payload)));

        return $next($request);
    }
}
