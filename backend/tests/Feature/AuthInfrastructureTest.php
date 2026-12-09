<?php

namespace Tests\Feature;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AuthInfrastructureTest extends TestCase
{
    private string $rateDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rateDirectory = sys_get_temp_dir().'/zylu-auth-http-'.bin2hex(random_bytes(12));
        config(['auth_rate_limit.directory' => $this->rateDirectory]);
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->startOfDay());

        Route::prefix('api/v1/test-auth')->group(function (): void {
            Route::post('register', fn (RegisterRequest $request) => response()->noContent())
                ->middleware(['auth.attempts:registration', 'json.object']);
            Route::post('login', function (LoginRequest $request) {
                return response()->json(['email' => $request->validated('email')]);
            })->middleware(['auth.attempts:login', 'json.object']);
            Route::get('protected', fn () => response()->noContent())->middleware('auth:sanctum');
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->rateDirectory)) {
            File::deleteDirectory($this->rateDirectory);
        }

        parent::tearDown();
    }

    public function test_api_errors_are_json_without_an_accept_header(): void
    {
        config(['app.debug' => true]);
        $this->get('/api/v1/test-auth/protected')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Invalid credentials or account unavailable.']);
        $this->get('/api/v1/missing')->assertNotFound()->assertExactJson(['message' => 'Not Found.']);
        $this->get('/api/v1/test-auth/login')->assertMethodNotAllowed()->assertHeader('Allow', 'POST');
        Route::get('/api/v1/test-auth/throttled', fn () => abort(429, '', ['Retry-After' => '15']));
        $this->get('/api/v1/test-auth/throttled')
            ->assertTooManyRequests()->assertHeader('Retry-After', '15')->assertExactJson(['message' => 'Too many attempts.']);
        $this->get('/')->assertOk();
        $this->get('/sanctum/csrf-cookie')->assertNotFound();
    }

    public function test_api_exception_rendering_and_reporting_hide_sensitive_details(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zylu-auth-log-');
        config([
            'app.debug' => true,
            'logging.default' => 'auth_infrastructure_test',
            'logging.channels.auth_infrastructure_test' => ['driver' => 'single', 'path' => $path],
        ]);
        Route::post('/api/v1/test-auth/failure', function (): never {
            throw new QueryException('test', 'INSERT INTO users VALUES (?)', ['binding-sentinel'], new RuntimeException('hash-sentinel'));
        });

        try {
            $this->withToken('bearer-sentinel')->postJson('/api/v1/test-auth/failure', [
                'password' => 'password-sentinel',
                'password_confirmation' => 'confirmation-sentinel',
            ])->assertInternalServerError()
                ->assertExactJson(['message' => 'An unexpected error occurred.']);

            $log = file_get_contents($path);
            $this->assertStringContainsString('Unexpected API error.', $log);
            $this->assertStringContainsString('QueryException', $log);
            foreach (['binding-sentinel', 'hash-sentinel', 'bearer-sentinel', 'password-sentinel', 'confirmation-sentinel', 'INSERT INTO users'] as $sentinel) {
                $this->assertStringNotContainsString($sentinel, $log);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_json_transport_separates_malformed_and_non_object_bodies(): void
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        $uri = '/api/v1/test-auth/register';

        $this->call('POST', $uri, [], [], [], $server, '{')->assertBadRequest();
        $this->call('POST', $uri, [], [], [], $server, '[]')->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->post($uri, ['email' => 'test@example.test'])->assertBadRequest();
        $this->call('POST', $uri, [], [], [], [], '{}')->assertBadRequest();
        $this->call('POST', $uri, [], [], [], $server, '  ')->assertBadRequest();
        $server += ['REMOTE_ADDR' => '127.0.0.2'];
        $this->call('POST', $uri, [], [], [], $server, "{\"name\":\"\xff\"}")->assertBadRequest();
        $this->call('POST', $uri, [], [], [], $server, 'null')
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->call('POST', $uri, [], [], [], $server, '123')->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->call('POST', $uri, [], [], [], $server, '{}')->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->call('POST', '/api/v1/test-auth/login', [], [], [], [
            'CONTENT_TYPE' => 'application/vnd.zylu+json; charset="UTF-8"',
        ], '{"email":" User@Example.test ","password":" "}')
            ->assertOk()->assertExactJson(['email' => 'user@example.test']);
    }

    public function test_registration_prioritizes_forbidden_keys_and_validates_the_body(): void
    {
        $uri = '/api/v1/test-auth/register';

        $this->postJson($uri, ['is_active' => null, 'is_long_serving' => false])->assertForbidden();
        $this->postJson($uri.'?email=query@example.test', ['extra' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('body')->assertJsonMissingValidationErrors(['extra', 'email']);
        $this->call('POST', $uri.'?email=query@example.test', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $payload = [
            'name' => '  Fixture Employee  ',
            'email' => ' Fixture@Example.test ',
            'department' => ' Engineering ',
            'designation' => 'Developer',
            'joining_date' => '2026-12-09',
            'password' => str_repeat('é', 36),
            'password_confirmation' => str_repeat('é', 36),
        ];
        $this->postJson($uri, $payload)->assertNoContent();

        $this->postJson($uri, array_replace($payload, [
            'joining_date' => '2026-12-10',
            'password' => str_repeat('é', 37),
            'password_confirmation' => 'different',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['joining_date', 'password', 'password_confirmation']);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2'])->postJson($uri, array_replace($payload, [
            'joining_date' => '2025-02-29',
            'password' => 'short',
            'password_confirmation' => 'short',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['joining_date', 'password']);
    }

    public function test_unsupported_property_names_and_values_are_absent_from_responses_and_logs(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zylu-auth-unknown-');
        config([
            'app.debug' => true,
            'logging.default' => 'auth_unsupported_fields_test',
            'logging.channels.auth_unsupported_fields_test' => ['driver' => 'single', 'path' => $path],
        ]);

        try {
            Log::info('Unsupported-field log capture started.');
            foreach (['register', 'login'] as $operation) {
                $this->postJson('/api/v1/test-auth/'.$operation, [
                    $operation.'-sensitive-key-sentinel' => 'sensitive-value-sentinel',
                    'another-unsupported-key-sentinel' => ['nested-key-sentinel' => 'nested-value-sentinel'],
                ])->assertUnprocessable()->assertExactJson([
                    'message' => 'The given data was invalid.',
                    'errors' => ['body' => ['The request contains unsupported fields.']],
                ]);
            }

            $log = file_get_contents($path);
            $this->assertStringContainsString('Unsupported-field log capture started.', $log);
            $this->assertStringNotContainsString('-sentinel', $log);
        } finally {
            unlink($path);
        }
    }

    public function test_all_forbidden_registration_keys_precede_unknown_and_invalid_fields(): void
    {
        $fields = [
            'id', 'user_id', 'employee_id', 'employee_code', 'role', 'status', 'is_active',
            'deleted_at', 'tenure_years', 'tenure_months', 'is_long_serving',
        ];

        foreach ($fields as $index => $field) {
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.'.($index + 1)])
                ->postJson('/api/v1/test-auth/register', [
                    $field => null,
                    'unknown-key-sentinel' => 'unknown-value-sentinel',
                    'name' => [],
                ])
                ->assertForbidden()
                ->assertExactJson(['message' => 'This action is forbidden.']);
        }
    }

    public function test_unlisted_server_managed_registration_metadata_is_unsupported(): void
    {
        foreach (['created_at', 'updated_at', 'email_verified_at', 'remember_token'] as $field) {
            $this->postJson('/api/v1/test-auth/register', [$field => null])
                ->assertUnprocessable()->assertExactJson([
                    'message' => 'The given data was invalid.',
                    'errors' => ['body' => ['The request contains unsupported fields.']],
                ]);
        }
    }

    public function test_password_bytes_are_preserved_and_nul_is_rejected_before_bcrypt(): void
    {
        $this->assertInstanceOf(BcryptHasher::class, Hash::driver());
        try {
            password_hash("test\0fixture", PASSWORD_BCRYPT);
            $this->fail('PHP bcrypt unexpectedly accepted the embedded NUL.');
        } catch (\ValueError $exception) {
            $this->assertStringContainsString('null character', $exception->getMessage());
        }

        $password = '  eight字  ';
        Route::post('/api/v1/test-auth/password', function (RegisterRequest $request) use ($password) {
            $this->assertSame($password, $request->validated('password'));
            $this->assertSame($password, $request->validated('password_confirmation'));

            return response()->noContent();
        })->middleware('json.object');

        $payload = [
            'name' => 'Fixture Employee',
            'email' => 'fixture@example.test',
            'department' => 'Engineering',
            'designation' => 'Developer',
            'joining_date' => '2026-12-09',
            'password' => $password,
            'password_confirmation' => $password,
        ];
        $this->postJson('/api/v1/test-auth/password', $payload)->assertNoContent();
        $this->postJson('/api/v1/test-auth/register', array_replace($payload, [
            'password' => "fixture\0password",
            'password_confirmation' => "fixture\0password",
        ]))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/test-auth/login', ['email' => $payload['email'], 'password' => "a\0b"])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_field_lengths_types_and_exact_calendar_format_are_validated(): void
    {
        $this->postJson('/api/v1/test-auth/register', [
            'name' => str_repeat('x', 151),
            'email' => str_repeat('x', 150).'@example.test',
            'department' => str_repeat('x', 101),
            'designation' => str_repeat('x', 101),
            'joining_date' => '2026-12-9',
            'password' => 12345678,
            'password_confirmation' => '12345678',
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'name', 'email', 'department', 'designation', 'joining_date', 'password', 'password_confirmation',
        ]);

        $this->postJson('/api/v1/test-auth/login', ['email' => 'test@example.test', 'password' => 'x'])->assertOk();
        $this->postJson('/api/v1/test-auth/login', ['email' => 'test@example.test', 'password' => str_repeat('é', 37)])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_login_limit_uses_normalized_email_and_ip_and_counts_successes(): void
    {
        $uri = '/api/v1/test-auth/login';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($uri, ['email' => ' Fixture@Example.test ', 'password' => ' '])
                ->assertOk()->assertExactJson(['email' => 'fixture@example.test']);
        }

        $this->postJson($uri, ['email' => 'fixture@example.test', 'password' => 'x'])
            ->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->postJson($uri, ['email' => 'other@example.test', 'password' => 'x'])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2'])
            ->postJson($uri, ['email' => 'fixture@example.test', 'password' => 'x'])->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->travel(61)->seconds();
        $this->postJson($uri, ['email' => 'fixture@example.test', 'password' => 'x'])->assertOk();
    }

    public function test_invalid_login_emails_share_a_limited_ip_bucket(): void
    {
        $uri = '/api/v1/test-auth/login';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($uri.'?email=fixture@example.test', ['email' => ['invalid', $attempt], 'password' => 'x'])
                ->assertUnprocessable()->assertJsonValidationErrors('email');
        }

        $this->postJson($uri, ['email' => 'different-invalid', 'password' => 'x'])->assertTooManyRequests();
        $this->postJson($uri, ['email' => 'fixture@example.test', 'password' => 'x'])->assertOk();
    }

    public function test_registration_limit_counts_attempts_by_ip_across_emails(): void
    {
        $uri = '/api/v1/test-auth/register';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($uri, ['email' => "fixture{$attempt}@example.test"])->assertUnprocessable();
        }

        $this->postJson($uri, ['email' => 'fixture6@example.test'])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2'])
            ->postJson($uri, ['email' => 'fixture6@example.test'])->assertUnprocessable();
    }

    public function test_malformed_attempts_count_and_rate_admission_precedes_validation(): void
    {
        $uri = '/api/v1/test-auth/register';
        $server = ['CONTENT_TYPE' => 'application/json'];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->call('POST', $uri, [], [], [], $server, '{')->assertBadRequest();
        }

        $this->call('POST', $uri, [], [], [], $server, '{')->assertTooManyRequests()->assertHeader('Retry-After', '60');
        $this->postJson($uri, ['role' => 'super_admin'])->assertTooManyRequests();
        $this->postJson('/api/v1/test-auth/login', ['email' => 'fixture@example.test', 'password' => 'x'])->assertOk();
    }

    public function test_rate_storage_failure_returns_sanitized_500_before_transport(): void
    {
        file_put_contents($this->rateDirectory, '');
        $logFile = tempnam(sys_get_temp_dir(), 'zylu-admission-log-');
        config([
            'logging.default' => 'rate_failure_test',
            'logging.channels.rate_failure_test' => ['driver' => 'single', 'path' => $logFile],
        ]);

        try {
            $this->call('POST', '/api/v1/test-auth/login', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{')
                ->assertInternalServerError()
                ->assertExactJson(['message' => 'An unexpected error occurred.']);
            $log = file_get_contents($logFile);
            $this->assertStringContainsString('Unexpected API error.', $log);
            $this->assertStringNotContainsString($this->rateDirectory, $log);
        } finally {
            unlink($logFile);
            unlink($this->rateDirectory);
        }
    }

    public function test_backward_clock_step_preserves_counter_and_releases_lock(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zylu-rate-clock-');
        config([
            'app.debug' => true,
            'logging.default' => 'rate_clock_test',
            'logging.channels.rate_clock_test' => ['driver' => 'single', 'path' => $path],
        ]);
        $uri = '/api/v1/test-auth/login';
        $payload = ['email' => 'clock@example.test', 'password' => 'credential-sentinel'];

        try {
            $this->postJson($uri, $payload)->assertOk();
            [$counterPath] = glob($this->rateDirectory.'/*.json');
            [$lockPath] = glob($this->rateDirectory.'/*.lock');
            $before = file_get_contents($counterPath);
            $initial = json_decode($before, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(1, $initial['attempts']);

            $this->travel(-20)->seconds();
            $this->assertGreaterThan(60, $initial['expires_at'] - now('UTC')->getTimestamp());
            $this->postJson($uri, $payload)
                ->assertInternalServerError()
                ->assertExactJson(['message' => 'An unexpected error occurred.']);
            $this->assertSame($before, file_get_contents($counterPath));
            $this->assertCount(1, glob($this->rateDirectory.'/*.json'));

            $handle = fopen($lockPath, 'r+b');
            try {
                $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            } finally {
                fclose($handle);
            }

            $this->travel(20)->seconds();
            $this->postJson($uri, $payload)->assertOk();
            $after = json_decode(file_get_contents($counterPath), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['expires_at' => $initial['expires_at'], 'attempts' => 2], $after);

            $log = file_get_contents($path);
            $this->assertStringContainsString('Unexpected API error.', $log);
            foreach (['credential-sentinel', 'clock@example.test', $this->rateDirectory, basename($lockPath)] as $sentinel) {
                $this->assertStringNotContainsString($sentinel, $log);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_sanctum_migration_and_bearer_only_guard_on_isolated_sqlite(): void
    {
        $this->useIsolatedSqlite();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertDatabaseCount('migrations', 6);
        $this->assertTrue(Schema::hasColumns('personal_access_tokens', ['tokenable_type', 'tokenable_id', 'expires_at', 'last_used_at']));
        $this->assertTrue(Schema::hasIndex('personal_access_tokens', ['tokenable_type', 'tokenable_id']));
        $this->assertTrue(Schema::hasIndex('personal_access_tokens', ['token'], 'unique'));
        $this->assertTrue(Schema::hasIndex('personal_access_tokens', ['expires_at']));

        $user = User::factory()->create();
        $expired = $user->createToken('expired fixture', ['*'], now('UTC')->subSecond());
        $token = $user->createToken('valid fixture', ['*'], now('UTC')->addDay());
        $this->assertSame(1440, config('sanctum.expiration'));
        $this->actingAs($user, 'web')->get('/api/v1/test-auth/protected')->assertUnauthorized();
        $this->withToken($expired->plainTextToken)->get('/api/v1/test-auth/protected')->assertUnauthorized();
        $this->withToken($token->plainTextToken)->get('/api/v1/test-auth/protected')->assertNoContent();
        $this->assertNull($token->accessToken->refresh()->last_used_at);
    }

    public function test_token_migration_upgrades_and_rolls_back_the_previous_schema(): void
    {
        $this->useIsolatedSqlite();
        $paths = glob(database_path('migrations/*.php'));
        $previous = array_values(array_filter($paths, fn ($path) => ! str_contains($path, 'personal_access_tokens')));
        $this->assertSame(0, Artisan::call('migrate', ['--realpath' => true, '--path' => $previous, '--force' => true]), Artisan::output());
        $this->assertDatabaseCount('migrations', 5);
        $user = User::factory()->create();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
        $this->assertDatabaseCount('migrations', 5);
        $this->assertModelExists($user);
        $this->assertTrue(Schema::hasIndex('employees', ['employee_code'], 'unique'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertDatabaseCount('migrations', 6);
        $this->assertTrue(Schema::hasTable('personal_access_tokens'));
    }

    private function useIsolatedSqlite(): void
    {
        config(['database.connections.auth_infrastructure_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('auth_infrastructure_test');

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
    }
}
