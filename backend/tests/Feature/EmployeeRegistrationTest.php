<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeCodeGenerator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeRegistrationTest extends TestCase
{
    private const ROUTE = '/api/v1/auth/register';

    private string $rateDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rateDirectory = sys_get_temp_dir().'/zylu-registration-'.bin2hex(random_bytes(12));
        config([
            'auth_rate_limit.directory' => $this->rateDirectory,
            'database.connections.registration_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::setDefaultConnection('registration_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->startOfDay());
    }

    protected function tearDown(): void
    {
        if (isset($this->rateDirectory)) {
            File::deleteDirectory($this->rateDirectory);
        }

        parent::tearDown();
    }

    public function test_registration_persists_the_exact_password_and_returns_only_the_identity(): void
    {
        User::factory()->superAdmin()->create();
        $payload = $this->payload(['name' => '  Fixture Person  ', 'email' => '  Account@EXAMPLE.test  ']);

        $response = $this->postJson(self::ROUTE, $payload)->assertCreated();

        $user = User::query()->where('email', 'account@example.test')->firstOrFail();
        $employee = $user->employee()->firstOrFail();
        $response->assertExactJson(['data' => [
            'id' => $user->id,
            'name' => 'Fixture Person',
            'email' => 'account@example.test',
            'role' => 'employee',
            'employee_id' => $employee->id,
        ]]);
        $this->assertSame($user->id, $employee->user_id);
        $this->assertSame(UserRole::Employee, $user->role);
        $this->assertTrue($employee->is_active);
        $this->assertMatchesRegularExpression('/\AEMP-[0-9A-F]{12}\z/', $employee->employee_code);
        $this->assertSame('Engineering', $employee->department);
        $this->assertSame('Developer', $employee->designation);
        $this->assertSame('2020-02-29', $employee->joining_date->toDateString());
        $this->assertTrue(Hash::check($payload['password'], $user->password));
        $this->assertFalse(Hash::check(trim($payload['password']), $user->password));
        $this->assertTrue($payload['password'] !== $user->password, 'The stored password must differ from plaintext.');
        $this->assertArrayNotHasKey('password_confirmation', $user->getAttributes());
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[DataProvider('reservedEmails')]
    public function test_database_reserves_email_even_when_the_profile_is_inactive_or_deleted(string $profileState, string $email): void
    {
        $canonical = 'reserved@example.test';
        $user = $profileState === 'super_admin'
            ? User::factory()->superAdmin()->create(['email' => $canonical])
            : User::factory()->create(['email' => $canonical]);

        if ($profileState !== 'super_admin') {
            $employee = Employee::factory()->for($user)->create(['is_active' => $profileState !== 'inactive']);
            if ($profileState === 'deleted') {
                $employee->delete();
            }
        }
        $beforeUsers = DB::table('users')->orderBy('id')->get()->toJson();
        $beforeEmployees = DB::table('employees')->orderBy('id')->get()->toJson();

        $this->postJson(self::ROUTE, $this->payload(['email' => $email]))
            ->assertUnprocessable()->assertExactJson([
                'message' => 'The given data was invalid.',
                'errors' => ['email' => ['The email has already been taken.']],
            ]);

        $this->assertTrue($beforeUsers === DB::table('users')->orderBy('id')->get()->toJson(), 'User rows changed.');
        $this->assertSame($beforeEmployees, DB::table('employees')->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public static function reservedEmails(): array
    {
        return [
            'existing employee' => ['active', 'reserved@example.test'],
            'case variant' => ['active', 'RESERVED@EXAMPLE.TEST'],
            'whitespace variant' => ['active', ' reserved@example.test '],
            'inactive employee' => ['inactive', 'reserved@example.test'],
            'soft-deleted profile' => ['deleted', 'reserved@example.test'],
            'Super Admin' => ['super_admin', 'reserved@example.test'],
        ];
    }

    public function test_registration_maps_a_competing_canonical_email_commit_to_validation(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zylu-registration-race-');
        $this->assertNotFalse($path);
        try {
            $connection = ['driver' => 'sqlite', 'database' => $path, 'foreign_key_constraints' => true];
            config(['database.connections.race_request' => $connection, 'database.connections.race_winner' => $connection]);
            DB::setDefaultConnection('race_request');
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
            $this->assertNotSame(DB::connection()->getPdo(), DB::connection('race_winner')->getPdo());

            $payload = $this->payload(['email' => ' ACCOUNT@EXAMPLE.test ']);
            $generator = Mockery::mock(EmployeeCodeGenerator::class);
            $generator->shouldReceive('generate')->once()->andReturnUsing(function () use ($payload): string {
                // The request has passed validation and has yet to begin its write transaction.
                DB::setDefaultConnection('race_winner');
                try {
                    (new EmployeeAccountService(new EmployeeCodeGenerator))->create(
                        'Winning Employee', 'account@example.test', $payload['department'],
                        $payload['designation'], $payload['joining_date'], $payload['password'],
                    );
                } finally {
                    DB::setDefaultConnection('race_request');
                }

                return 'EMP-000000000001';
            });
            $this->app->instance(EmployeeCodeGenerator::class, $generator);

            $this->postJson(self::ROUTE, $payload)->assertUnprocessable()
                ->assertJsonValidationErrors('email');
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('employees', 1);
            $winner = User::query()->where('email', 'account@example.test')->firstOrFail();
            $this->assertSame('Winning Employee', $winner->name);
            $this->assertNotNull($winner->employee);
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        } finally {
            DB::purge('race_request');
            DB::purge('race_winner');
            DB::setDefaultConnection('registration_test');
            unlink($path);
        }
    }

    public function test_production_route_preserves_validation_and_transport_precedence(): void
    {
        $this->postJson(self::ROUTE, ['role' => null, 'unsupported' => true, 'name' => []])->assertForbidden();
        $this->postJson(self::ROUTE, ['unsupported-key-sentinel' => 'unsupported-value-sentinel'])
            ->assertUnprocessable()->assertExactJson([
                'message' => 'The given data was invalid.',
                'errors' => ['body' => ['The request contains unsupported fields.']],
            ]);
        $this->call('POST', self::ROUTE.'?email=query@example.test', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')
            ->assertUnprocessable()->assertJsonValidationErrors([
                'name', 'email', 'department', 'designation', 'joining_date', 'password', 'password_confirmation',
            ]);
        $this->postJson(self::ROUTE, $this->payload([
            'joining_date' => '2026-12-10',
            'password' => str_repeat('é', 37),
            'password_confirmation' => 'different-confirmation',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['joining_date', 'password', 'password_confirmation']);
        $this->call('POST', self::ROUTE, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{')
            ->assertBadRequest()->assertExactJson(['message' => 'Invalid JSON request body.']);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_success_and_validation_failures_both_count_toward_registration_admission(): void
    {
        $this->postJson(self::ROUTE, $this->payload())->assertCreated();
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->postJson(self::ROUTE, ['email' => "invalid-{$attempt}@example.test"])
                ->assertUnprocessable();
        }

        $this->call('POST', self::ROUTE, [], [], [], ['CONTENT_TYPE' => 'application/json'], '{')
            ->assertTooManyRequests()->assertHeader('Retry-After', '60')
            ->assertExactJson(['message' => 'Too many attempts.']);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('employees', 1);
    }

    public function test_exhausted_code_candidates_return_a_generic_error_without_an_orphan(): void
    {
        $code = 'EMP-000000000001';
        Employee::factory()->create(['employee_code' => $code]);
        $generator = Mockery::mock(EmployeeCodeGenerator::class);
        $generator->shouldReceive('generate')->times(3)->andReturn($code);
        $this->app->instance(EmployeeCodeGenerator::class, $generator);
        config(['logging.default' => 'null', 'app.debug' => true]);

        $this->postJson(self::ROUTE, $this->payload())
            ->assertInternalServerError()
            ->assertExactJson(['message' => 'An unexpected error occurred.']);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseMissing('users', ['email' => 'account@example.test']);
    }

    public function test_unexpected_persistence_failure_is_atomic_and_sanitized_even_in_debug_mode(): void
    {
        $logPath = tempnam(sys_get_temp_dir(), 'zylu-registration-log-');
        config([
            'app.debug' => true,
            'logging.default' => 'registration_failure_test',
            'logging.channels.registration_failure_test' => ['driver' => 'single', 'path' => $logPath],
        ]);
        DB::unprepared("CREATE TRIGGER fixture_reject_profile BEFORE INSERT ON employees
            BEGIN SELECT RAISE(ABORT, 'private-engine-sentinel'); END");

        $writtenHash = null;
        DB::listen(static function (QueryExecuted $query) use (&$writtenHash): void {
            if (! str_starts_with($query->sql, 'insert into "users"')) {
                return;
            }
            foreach ($query->bindings as $binding) {
                if (is_string($binding) && str_starts_with($binding, '$2y$')) {
                    $writtenHash = $binding;
                }
            }
        });
        $payload = $this->payload([
            'name' => 'user-binding-sentinel',
            'designation' => 'profile-binding-sentinel',
            'password' => ' exact-password-sentinel ',
            'password_confirmation' => ' exact-password-sentinel ',
        ]);

        try {
            $response = $this->postJson(self::ROUTE, $payload)
                ->assertInternalServerError()
                ->assertExactJson(['message' => 'An unexpected error occurred.']);
            $this->assertNotNull($writtenHash, 'The user insert must have bound a real password hash before the profile failure.');
            $log = file_get_contents($logPath);
            $this->assertStringContainsString('Unexpected API error.', $log);
            $this->assertStringContainsString('QueryException', $log);

            foreach ([$writtenHash, $payload['password'], $payload['password_confirmation'], $payload['name'],
                $payload['designation'], 'private-engine-sentinel', 'insert into'] as $sentinel) {
                $this->assertFalse(str_contains($log, $sentinel), 'A persistence diagnostic leaked sensitive data.');
                $this->assertFalse(str_contains($response->getContent(), $sentinel), 'A response leaked sensitive data.');
            }
        } finally {
            unlink($logPath);
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());

        DB::unprepared('DROP TRIGGER fixture_reject_profile');
        $this->postJson(self::ROUTE, $payload)->assertCreated();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Fixture Person',
            'email' => 'account@example.test',
            'department' => 'Engineering',
            'designation' => 'Developer',
            'joining_date' => '2020-02-29',
            'password' => ' exact-fixture-password ',
            'password_confirmation' => ' exact-fixture-password ',
        ], $overrides);
    }
}
