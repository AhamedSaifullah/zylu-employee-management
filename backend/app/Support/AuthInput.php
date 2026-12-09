<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JsonException;
use Symfony\Component\HttpFoundation\HeaderUtils;

class AuthInput
{
    public const EMAIL_RULES = ['bail', 'required', 'string', 'max:150', 'email:rfc'];

    public static function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    public static function decodeJson(Request $request): mixed
    {
        if (! self::supportsMediaType($request->headers->get('Content-Type', ''))) {
            throw new JsonException('A JSON content type is required.');
        }

        return json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
    }

    private static function supportsMediaType(string $header): bool
    {
        $parts = HeaderUtils::split($header, ';=');
        $type = strtolower($parts[0][0] ?? '');
        if (count($parts[0] ?? []) !== 1
            || ! preg_match("~^application/(?:json|[a-z0-9!#$%&'*+.^_\\x60|\\~-]+\\+json)$~D", $type)) {
            return false;
        }

        foreach (array_slice($parts, 1) as $parameter) {
            if (count($parameter) !== 2 || (strtolower($parameter[0]) === 'charset'
                && strtolower($parameter[1]) !== 'utf-8')) {
                return false;
            }
        }

        return true;
    }
}
