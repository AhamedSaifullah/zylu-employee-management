<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DuplicateEmployeeEmail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthenticationService;
use App\Services\EmployeeAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request, EmployeeAccountService $accounts): JsonResponse
    {
        $input = $request->validated();

        try {
            $user = $accounts->create(
                name: $input['name'],
                email: $input['email'],
                department: $input['department'],
                designation: $input['designation'],
                joiningDate: $input['joining_date'],
                password: $input['password'],
            );
        } catch (DuplicateEmployeeEmail) {
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function login(LoginRequest $request, AuthenticationService $authentication): JsonResponse
    {
        $input = $request->validated();
        ['user' => $user, 'token' => $token] = $authentication->login($input['email'], $input['password']);

        return response()->json(['data' => [
            'access_token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->accessToken->expires_at->toIso8601ZuluString(),
            'user' => (new UserResource($user))->resolve($request),
        ]]);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function logout(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();
        $matchingToken = $token->newModelQuery()->whereKey($token->getKey())
            ->where('token', $token->getRawOriginal('token'))->useWritePdo();
        $deleted = $matchingToken->delete();

        if ($deleted !== 1 && ($deleted !== 0 || $matchingToken->exists())) {
            throw new RuntimeException('Could not revoke the current token.');
        }

        return response()->noContent();
    }
}
