<?php

namespace App\Services;

use App\Models\User;
use App\Support\AuthInput;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\NewAccessToken;
use RuntimeException;
use SensitiveParameter;

class AuthenticationService
{
    // Cost-12 bcrypt of a discarded random value, matching the local hashing configuration.
    private const DUMMY_HASH = '$2y$12$apv2nhFeJC8rs3OPtiYFAOEQQov/11SjxTGrYyBIaxrktwMCA4yUC';

    public function __construct(
        private readonly AccountEligibilityService $eligibility,
        private readonly SqliteWriteTransaction $transaction,
    ) {}

    /** @return array{user: User, token: NewAccessToken} */
    public function login(string $email, #[SensitiveParameter] string $password): array
    {
        $email = AuthInput::normalizeEmail($email);
        $user = User::query()->where('email', $email)->first();
        $hash = $user?->getRawOriginal('password');
        $usableHash = is_string($hash) && Hash::info($hash)['algoName'] === 'bcrypt';
        $verified = Hash::check($password, $usableHash ? $hash : self::DUMMY_HASH);

        if ($user === null || ! $usableHash || ! $verified) {
            throw new AuthenticationException;
        }

        return $this->transaction->run($user->getConnection(), function (Connection $connection) use ($user, $email, $hash) {
            $current = User::on($connection->getName())->find($user->getKey());
            $currentHash = $current?->getRawOriginal('password');
            if ($current === null || $current->email !== $email || ! is_string($currentHash)
                || ! hash_equals($hash, $currentHash) || ! $this->eligibility->allows($current)) {
                throw new AuthenticationException;
            }

            if ($current->tokens()->getRelated()->getConnection() !== $connection) {
                throw new RuntimeException('Token persistence does not share the account connection.');
            }

            return [
                'user' => $current,
                'token' => $current->createToken('employee-management', ['*'], now('UTC')->addHours(24)),
            ];
        });
    }
}
