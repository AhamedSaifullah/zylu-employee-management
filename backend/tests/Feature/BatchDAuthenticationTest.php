<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\SqliteWriteTransaction;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BatchDAuthenticationTest extends TestCase
{
    private const LOGIN = '/api/v1/auth/login';

    private const REGISTER = '/api/v1/auth/register';

    private const ME = '/api/v1/auth/me';

    private const LOGOUT = '/api/v1/auth/logout';

    private const UNAVAILABLE = ['message' => 'Invalid credentials or account unavailable.'];

    private string $rateDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rateDirectory = sys_get_temp_dir().'/zylu-batch-d-rate-'.bin2hex(random_bytes(12));
        config([
            'auth_rate_limit.directory' => $this->rateDirectory,
            'database.connections.batch_d_auth' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::setDefaultConnection('batch_d_auth');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        if (isset($this->rateDirectory)) {
            File::deleteDirectory($this->rateDirectory);
        }

        parent::tearDown();
    }

    public function test_employee_login_issues_an_exact_24_hour_hashed_token_without_changing_other_tokens(): void
    {
        $password = ' exact-password ';
        $user = User::factory()->create(['email' => 'employee@example.test', 'password' => $password]);
        $employee = Employee::factory()->for($user)->create();
        $existing = $user->createToken('existing');
        $originalHash = $user->getRawOriginal('password');

        $login = $this->postJson(self::LOGIN, ['email' => ' EMPLOYEE@EXAMPLE.test ', 'password' => $password])->assertOk();
        $plain = $login->json('data.access_token');
        $identity = $this->identity($user, $employee->id);
        $login->assertExactJson(['data' => [
            'access_token' => $plain,
            'token_type' => 'Bearer',
            'expires_at' => '2026-12-10T12:00:00Z',
            'user' => $identity,
        ]]);

        [$id, $secret] = explode('|', $plain, 2);
        $stored = $user->tokens()->findOrFail($id);
        $this->assertTrue(hash_equals(hash('sha256', $secret), $stored->getRawOriginal('token')));
        $this->assertFalse($secret === $stored->getRawOriginal('token'));
        $this->assertSame('2026-12-10 12:00:00', $stored->getRawOriginal('expires_at'));
        $this->assertSame(1440, config('sanctum.expiration'));
        $this->assertModelExists($existing->accessToken);
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->assertTrue(hash_equals($originalHash, $user->refresh()->getRawOriginal('password')));

        $this->withToken($plain)->get(self::ME)->assertOk()->assertExactJson(['data' => $identity]);
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:59:59', 'UTC'));
        $this->get(self::ME)->assertOk();
        $this->travel(1)->second();
        $this->get(self::ME)->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->assertNull($stored->refresh()->last_used_at);
    }

    public function test_super_admin_login_and_current_user_have_no_employee_profile(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $login = $this->postJson(self::LOGIN, ['email' => $admin->email, 'password' => 'password'])->assertOk();
        $token = $login->json('data.access_token');
        $identity = $this->identity($admin);

        $login->assertExactJson(['data' => [
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_at' => '2026-12-10T12:00:00Z',
            'user' => $identity,
        ]]);
        $this->withToken($token)->get(self::ME)->assertOk()->assertExactJson(['data' => $identity]);
    }

    public function test_global_expiration_applies_even_if_the_stored_expiry_is_later(): void
    {
        $token = Employee::factory()->create()->user->createToken('fixture', ['*'], now()->addDays(2));

        $this->travel(24)->hours();

        $this->withToken($token->plainTextToken)->get(self::ME)->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->assertModelExists($token->accessToken);
    }

    public function test_earlier_explicit_expiry_is_exclusive_and_at_expiry_does_not_block_guest_access(): void
    {
        $owner = Employee::factory()->create()->user;
        $token = $owner->createToken('short expiry', ['*'], now()->addMinutes(10));
        $this->withToken($token->plainTextToken);

        $this->travel(599)->seconds();
        $this->get(self::ME)->assertOk();
        $this->travel(1)->second();
        $this->get(self::ME)->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->postJson(self::REGISTER, ['name' => 'Still a guest'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->travel(1)->second();
        $this->get(self::ME)->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->assertModelExists($token->accessToken);
        $this->assertNull($token->accessToken->refresh()->last_used_at);
    }

    #[DataProvider('unavailableAccounts')]
    public function test_unavailable_accounts_and_wrong_credentials_have_the_same_response(string $state): void
    {
        $email = 'unavailable@example.test';
        if ($state !== 'unknown email') {
            $user = $state === 'admin with deleted profile'
                ? User::factory()->superAdmin()->create(['email' => $email])
                : User::factory()->create(['email' => $email]);
            if ($state !== 'missing profile') {
                $employee = Employee::factory()->for($user)->create(['is_active' => $state !== 'inactive']);
                if (in_array($state, ['deleted', 'admin with deleted profile'], true)) {
                    $employee->delete();
                }
            }
            if ($state === 'unsupported role') {
                DB::statement('PRAGMA ignore_check_constraints = ON');
                try {
                    DB::table('users')->where('id', $user->id)->update(['role' => 'unsupported']);
                } finally {
                    DB::statement('PRAGMA ignore_check_constraints = OFF');
                }
            }
            if ($state === 'invalid status') {
                DB::table('employees')->where('user_id', $user->id)->update(['is_active' => 2]);
            }
        }

        $this->postJson(self::LOGIN, [
            'email' => $email,
            'password' => $state === 'wrong password' ? 'wrong' : 'password',
        ])->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame(0, DB::transactionLevel());
    }

    public static function unavailableAccounts(): array
    {
        return array_map(fn ($state) => [$state], [
            'unknown email', 'wrong password', 'inactive', 'deleted', 'missing profile',
            'admin with deleted profile', 'unsupported role', 'invalid status',
        ]);
    }

    public function test_unknown_email_checks_one_dummy_bcrypt_hash_outside_a_transaction(): void
    {
        $hasher = new class extends BcryptHasher
        {
            public array $checks = [];

            public function check($value, $hashedValue, array $options = [])
            {
                $this->checks[] = [DB::transactionLevel(), password_get_info($hashedValue)];

                return parent::check($value, $hashedValue, $options);
            }
        };
        Hash::extend('batch-d-observed-bcrypt', fn () => $hasher);
        config(['hashing.driver' => 'batch-d-observed-bcrypt']);

        $this->postJson(self::LOGIN, ['email' => 'missing@example.test', 'password' => 'fixture'])
            ->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);

        $this->assertCount(1, $hasher->checks);
        $this->assertSame(0, $hasher->checks[0][0]);
        $this->assertSame('bcrypt', $hasher->checks[0][1]['algoName']);
        $this->assertSame(12, $hasher->checks[0][1]['options']['cost']);
    }

    public function test_unusable_stored_hash_uses_dummy_bcrypt_without_rewriting_the_account(): void
    {
        $user = Employee::factory()->create()->user;
        $unusable = 'unusable-hash-fixture';
        DB::table('users')->where('id', $user->id)->update(['password' => $unusable]);
        $hasher = new class extends BcryptHasher
        {
            public array $checks = [];

            public function check($value, $hashedValue, array $options = [])
            {
                $this->checks[] = [DB::transactionLevel(), password_get_info($hashedValue)];

                return parent::check($value, $hashedValue, $options);
            }
        };
        Hash::extend('batch-d-unusable-bcrypt', fn () => $hasher);
        config(['hashing.driver' => 'batch-d-unusable-bcrypt']);

        $this->postJson(self::LOGIN, ['email' => $user->email, 'password' => 'password'])
            ->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->assertSame([[0, ['algo' => '2y', 'algoName' => 'bcrypt', 'options' => ['cost' => 12]]]], $hasher->checks);
        $this->assertSame($unusable, $user->refresh()->getRawOriginal('password'));
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[DataProvider('stateChanges')]
    public function test_login_rechecks_credential_and_eligibility_after_writer_reservation(string $change): void
    {
        $employee = Employee::factory()->create();
        $user = $employee->user;
        $mutate = match ($change) {
            'changed password' => fn () => $user->update(['password' => 'new-fixture-password']),
            'now inactive' => fn () => $employee->update(['is_active' => false]),
            'changed email' => fn () => $user->update(['email' => 'updated@example.test']),
            'now deleted' => fn () => $employee->delete(),
        };
        $transaction = new class($mutate) extends SqliteWriteTransaction
        {
            public int $retries = 0;

            public function __construct(private readonly Closure $mutate) {}

            public function run(Connection $connection, Closure $operation): mixed
            {
                ($this->mutate)();

                return parent::run($connection, $operation);
            }

            protected function pauseBeforeRetry(): void
            {
                $this->retries++;
            }
        };
        $this->app->instance(SqliteWriteTransaction::class, $transaction);

        $originalEmail = $user->email;
        $this->postJson(self::LOGIN, ['email' => $originalEmail, 'password' => 'password'])
            ->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame(0, $transaction->retries);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    public static function stateChanges(): array
    {
        return [['changed password'], ['now inactive'], ['changed email'], ['now deleted']];
    }

    public function test_login_admission_uses_canonical_email_and_does_not_reset_after_success(): void
    {
        $employee = Employee::factory()->create();
        $email = $employee->user->email;

        $this->postJson(self::LOGIN, ['email' => ' '.strtoupper($email).' ', 'password' => 'password'])->assertOk();
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->postJson(self::LOGIN, ['email' => $email])->assertUnprocessable()->assertJsonValidationErrors('password');
        }
        $this->postJson(self::LOGIN, ['email' => $email, 'password' => 'password'])
            ->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_eligible_bearers_follow_transport_and_quota_but_precede_request_field_validation(): void
    {
        $token = Employee::factory()->create()->user->createToken('fixture')->plainTextToken;
        $this->withToken($token);
        $json = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token];

        foreach ([self::REGISTER, self::LOGIN] as $uri) {
            $this->call('POST', $uri, [], [], [], $json, '{')->assertBadRequest();
            $this->call('POST', $uri, [], [], [], $json, '[]')->assertUnprocessable()->assertJsonValidationErrors('body');
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $this->postJson($uri, ['role' => null, 'unsupported' => true])->assertForbidden();
            }
            $this->call('POST', $uri, [], [], [], $json, '{')->assertTooManyRequests();
        }

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    #[DataProvider('guestBearers')]
    public function test_unusable_bearers_and_web_sessions_do_not_block_guest_registration_or_login(string $state): void
    {
        $owner = Employee::factory()->create();
        if ($state === 'session') {
            $this->actingAs($owner->user, 'web');
        } elseif ($state === 'invalid') {
            $this->withToken('999|invalid');
        } elseif ($state !== 'missing') {
            $token = $owner->user->createToken('fixture', ['*'], $state === 'expired' ? now()->subSecond() : null);
            $this->withToken($token->plainTextToken);

            if ($state === 'revoked') {
                $token->accessToken->delete();
            } elseif ($state === 'ineligible') {
                $owner->update(['is_active' => false]);
            }
        }

        $count = DB::table('personal_access_tokens')->count();
        $this->postJson(self::REGISTER, [
            'name' => 'Guest Fixture', 'email' => 'guest@example.test', 'department' => 'Engineering',
            'designation' => 'Developer', 'joining_date' => '2020-02-29',
            'password' => 'fixture-password', 'password_confirmation' => 'fixture-password',
        ])->assertCreated()->assertJsonPath('data.email', 'guest@example.test');
        $this->assertDatabaseCount('personal_access_tokens', $count);
        $this->postJson(self::LOGIN, ['email' => 'guest@example.test', 'password' => 'fixture-password'])
            ->assertOk()->assertJsonPath('data.user.email', 'guest@example.test');
        $this->assertDatabaseCount('personal_access_tokens', $count + 1);
    }

    public static function guestBearers(): array
    {
        return array_map(fn ($state) => [$state], ['missing', 'invalid', 'expired', 'revoked', 'ineligible', 'session']);
    }

    #[DataProvider('profileChanges')]
    public function test_protected_requests_check_current_account_state_without_revoking_tokens(string $change): void
    {
        $employee = Employee::factory()->create();
        $token = $employee->user->createToken('fixture');
        $this->withToken($token->plainTextToken)->get(self::ME)->assertOk();
        match ($change) {
            'inactive' => $employee->update(['is_active' => false]),
            'deleted' => $employee->delete(),
            'inconsistent' => DB::table('users')->where('id', $employee->user_id)->update(['role' => 'super_admin']),
        };

        $this->get(self::ME)->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->post(self::LOGOUT)->assertUnauthorized();
        $this->assertModelExists($token->accessToken);
    }

    public static function profileChanges(): array
    {
        return [['inactive'], ['deleted'], ['inconsistent']];
    }

    public function test_protected_routes_reject_malformed_unknown_and_non_persisted_authentication(): void
    {
        $user = Employee::factory()->create()->user;
        $this->get(self::ME)->assertUnauthorized();
        $this->post(self::LOGOUT)->assertUnauthorized();
        $this->actingAs($user, 'web')->get(self::ME)->assertUnauthorized();

        Sanctum::actingAs($user, ['*']);
        $this->get(self::ME)->assertUnauthorized();
        $this->withToken('123|wrong')->get(self::ME)->assertUnauthorized();

        $issued = $user->createToken('fixture');
        $this->withHeader('Authorization', 'Basic unrelated, Bearer '.$issued->plainTextToken)
            ->get(self::ME)->assertUnauthorized();
        $issued->accessToken->forceFill(['tokenable_type' => 'Unsupported\\Fixture'])->save();
        $this->withToken($issued->plainTextToken)->get(self::ME)->assertUnauthorized();
    }

    public function test_logout_revokes_only_the_current_token_and_returns_zero_bytes(): void
    {
        $user = Employee::factory()->create()->user;
        $first = $user->createToken('first');
        $other = $user->createToken('other');
        $anotherUser = Employee::factory()->create()->user->createToken('different user');

        $this->withToken($first->plainTextToken)->post(self::LOGOUT)->assertNoContent();
        $this->assertModelMissing($first->accessToken);
        $this->get(self::ME)->assertUnauthorized();
        $this->post(self::LOGOUT)->assertUnauthorized();
        $this->withToken($other->plainTextToken)->get(self::ME)->assertOk();
        $this->withToken($anotherUser->plainTextToken)->get(self::ME)->assertOk();
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('employees', 2);
        $this->assertDatabaseCount('personal_access_tokens', 2);
    }

    public function test_invalid_and_ambiguous_authorization_headers_are_rejected(): void
    {
        $issued = Employee::factory()->create()->user->createToken('fixture');
        $valid = 'Bearer '.$issued->plainTextToken;
        $kernel = $this->app->make(Kernel::class);
        foreach ([[$valid, $valid], [$valid.', '.$valid], ['Bearer '], ['Bearer malformed-id|secret'], ['Basic '.$issued->plainTextToken]] as $values) {
            $request = Request::create(self::ME);
            $request->headers->set('Authorization', $values);
            TestResponse::fromBaseResponse($kernel->handle($request))
                ->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        }

        $guestRequest = Request::create(self::REGISTER, 'POST', content: '{"name":"Fixture"}');
        $guestRequest->headers->set('Content-Type', 'application/json');
        $guestRequest->headers->set('Authorization', [$valid, $valid]);
        TestResponse::fromBaseResponse($kernel->handle($guestRequest))
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->withToken($issued->plainTextToken)->get(self::ME)->assertOk();
    }

    public function test_orphaned_token_and_wrong_secret_for_a_real_id_cannot_establish_bearer_identity(): void
    {
        $owner = Employee::factory()->create()->user;
        $valid = $owner->createToken('fixture');
        $orphan = $owner->createToken('orphan fixture');
        DB::table('personal_access_tokens')->where('id', $orphan->accessToken->id)->update(['tokenable_id' => 999999]);

        foreach ([$orphan->plainTextToken, $valid->accessToken->id.'|not-the-secret'] as $bearer) {
            $this->withToken($bearer)->get(self::ME)->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
            $this->postJson(self::REGISTER, ['name' => 'Fixture'])
                ->assertUnprocessable()->assertJsonValidationErrors('email');
        }

        $this->withToken($valid->plainTextToken)->get(self::ME)->assertOk();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->assertModelExists($orphan->accessToken);
    }

    public function test_logout_returns_empty_success_when_token_is_revoked_after_authentication(): void
    {
        $user = Employee::factory()->create()->user;
        $current = $user->createToken('current');
        $other = $user->createToken('other');
        $revokedAfterAuthentication = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($current, &$revokedAfterAuthentication): void {
            if (! str_starts_with($sql, 'delete from "personal_access_tokens"')) {
                return;
            }

            $this->assertSame($current->accessToken->id, request()->user()->currentAccessToken()->id);
            $delete = DB::connection()->getPdo()->prepare('DELETE FROM personal_access_tokens WHERE id = ? AND token = ?');
            $delete->execute([$current->accessToken->id, $current->accessToken->token]);
            $revokedAfterAuthentication = $delete->rowCount() === 1;
        });

        $this->withToken($current->plainTextToken)->post(self::LOGOUT)->assertNoContent();
        $this->assertTrue($revokedAfterAuthentication);
        $this->assertModelMissing($current->accessToken);
        $this->post(self::LOGOUT)->assertUnauthorized()->assertExactJson(self::UNAVAILABLE);
        $this->withToken($other->plainTextToken)->get(self::ME)->assertOk();
        $this->assertModelExists($other->accessToken);
    }

    public function test_logout_reports_failure_when_a_zero_row_delete_leaves_the_matching_token(): void
    {
        config(['logging.default' => 'null']);
        $user = Employee::factory()->create()->user;
        $current = $user->createToken('current');
        $other = $user->createToken('other');
        DB::unprepared('CREATE TRIGGER fixture_ignore_delete BEFORE DELETE ON personal_access_tokens
            BEGIN SELECT RAISE(IGNORE); END');

        $this->withToken($current->plainTextToken)->post(self::LOGOUT)->assertInternalServerError()
            ->assertExactJson(['message' => 'An unexpected error occurred.']);
        $this->assertModelExists($current->accessToken);
        $this->assertModelExists($other->accessToken);
        $this->assertDatabaseCount('personal_access_tokens', 2);
    }

    public function test_logout_does_not_claim_success_when_token_delete_fails(): void
    {
        config(['logging.default' => 'null']);
        $token = Employee::factory()->create()->user->createToken('fixture');
        DB::unprepared("CREATE TRIGGER fixture_reject_delete BEFORE DELETE ON personal_access_tokens
            BEGIN SELECT RAISE(ABORT, 'fixture delete failure'); END");

        $this->withToken($token->plainTextToken)->post(self::LOGOUT)->assertInternalServerError();
        $this->assertModelExists($token->accessToken);
    }

    public function test_optional_bearer_lookup_infrastructure_failure_does_not_continue_as_guest(): void
    {
        config(['logging.default' => 'null']);
        $token = Employee::factory()->create()->user->createToken('fixture');
        DB::statement('ALTER TABLE personal_access_tokens RENAME TO fixture_unavailable_tokens');

        $this->withToken($token->plainTextToken)->postJson(self::REGISTER, ['name' => 'Fixture'])
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'An unexpected error occurred.']);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_token_insert_failure_is_rolled_back_and_redacted_from_actual_logs(): void
    {
        $password = ' exact-login-password-sentinel ';
        $user = Employee::factory()->create()->user;
        $user->update(['password' => $password]);
        $hash = $user->getRawOriginal('password');
        $path = tempnam(sys_get_temp_dir(), 'zylu-auth-token-log-');
        config([
            'app.debug' => true,
            'sanctum.token_prefix' => 'plaintext-token-sentinel-',
            'logging.default' => 'token_failure_test',
            'logging.channels.token_failure_test' => ['driver' => 'single', 'path' => $path],
        ]);
        DB::unprepared("CREATE TRIGGER fixture_reject_token BEFORE INSERT ON personal_access_tokens
            BEGIN SELECT RAISE(ABORT, 'private-engine-sentinel'); END");

        $tokenHash = null;
        DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use (&$tokenHash): void {
            if (! str_starts_with($sql, 'insert into "personal_access_tokens"')) {
                return;
            }

            foreach ($bindings as $binding) {
                if (is_string($binding) && preg_match('/^[a-f0-9]{64}$/D', $binding)) {
                    $tokenHash = $binding;
                }
            }
        });

        try {
            $response = $this->withToken('header-sentinel')->postJson(self::LOGIN, [
                'email' => $user->email,
                'password' => $password,
            ])->assertInternalServerError()->assertExactJson(['message' => 'An unexpected error occurred.']);

            $this->assertNotNull($tokenHash);
            $log = file_get_contents($path);
            $this->assertStringContainsString('Unexpected API error.', $log);
            $this->assertStringContainsString('QueryException', $log);
            foreach ([$password, $hash, $tokenHash, 'plaintext-token-sentinel-', 'header-sentinel',
                $user->email, 'private-engine-sentinel', 'insert into'] as $secret) {
                $this->assertFalse(str_contains($log, $secret), 'A sensitive token diagnostic was logged.');
                $this->assertFalse(str_contains($response->getContent(), $secret), 'A sensitive token diagnostic was returned.');
            }
            $this->assertDatabaseCount('personal_access_tokens', 0);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        } finally {
            unlink($path);
        }
    }

    private function identity(User $user, ?int $employeeId = null): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'employee_id' => $employeeId,
        ];
    }
}
