<?php

namespace Tests\Feature;

use App\Exceptions\DuplicateEmployeeEmail;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeCodeGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Mockery;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class EmployeeAccountServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.account_creation_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('account_creation_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
    }

    public function test_retries_a_confirmed_code_collision_and_hashes_only_once_outside_the_transaction(): void
    {
        $reserved = 'EMP-000000000001';
        $available = 'EMP-000000000002';
        Employee::factory()->create(['employee_code' => $reserved])->delete();
        $hasher = new class(['rounds' => 4]) extends BcryptHasher
        {
            public int $calls = 0;

            public array $transactionLevels = [];

            public function make(#[\SensitiveParameter] $value, array $options = [])
            {
                $this->calls++;
                $this->transactionLevels[] = DB::transactionLevel();

                return parent::make($value, $options);
            }
        };
        Hash::extend('account-creation-fixture', fn () => $hasher);
        config(['hashing.driver' => 'account-creation-fixture']);

        $user = $this->createAccount($this->serviceWithCodes([$reserved, $available]), '  CASE@EXAMPLE.test  ');

        $this->assertSame(1, $hasher->calls);
        $this->assertSame([0], $hasher->transactionLevels);
        $this->assertSame('case@example.test', $user->email);
        $this->assertTrue($user->relationLoaded('employee'));
        $this->assertSame($available, $user->employee->employee_code);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('employees', 2);
        $this->assertSame(1, Employee::onlyTrashed()->where('employee_code', $reserved)->count());
        $this->assertCleanConnection();
    }

    public function test_three_code_collisions_roll_back_every_attempt_and_allow_a_later_create(): void
    {
        $reserved = 'EMP-000000000001';
        Employee::factory()->create(['employee_code' => $reserved]);

        try {
            $this->createAccount($this->serviceWithCodes([$reserved, $reserved, $reserved]));
            $this->fail('Expected the three code candidates to be exhausted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not allocate a unique employee code.', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('employees', 1);
        $this->assertDatabaseMissing('users', ['email' => 'service@example.test']);
        $this->assertCleanConnection();

        $this->createAccount($this->serviceWithCodes(['EMP-000000000002']));
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('employees', 2);
    }

    public function test_third_candidate_can_succeed_after_two_distinct_code_collisions(): void
    {
        $codes = ['EMP-000000000001', 'EMP-000000000002', 'EMP-000000000003'];
        Employee::factory()->create(['employee_code' => $codes[0]]);
        Employee::factory()->create(['employee_code' => $codes[1]]);

        $user = $this->createAccount($this->serviceWithCodes($codes));

        $this->assertSame($codes[2], $user->employee->employee_code);
        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('employees', 3);
        $this->assertCleanConnection();
    }

    public function test_duplicate_email_from_the_database_becomes_a_domain_failure(): void
    {
        $existing = Employee::factory()->create();
        $before = $existing->user->getAttributes();

        try {
            $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']), strtoupper($existing->user->email));
            $this->fail('Expected a duplicate email domain failure.');
        } catch (DuplicateEmployeeEmail) {
            $this->assertDatabaseHas('users', ['email' => $existing->user->email]);
        }

        $this->assertTrue($before === $existing->user->fresh()->getAttributes(), 'The original account changed.');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('employees', 1);
        $this->assertCleanConnection();
    }

    public function test_unrelated_unique_constraint_does_not_retry_or_leave_an_orphan(): void
    {
        $existing = Employee::factory()->create();
        DB::unprepared('CREATE TRIGGER fixture_reject_owner BEFORE INSERT ON employees
            BEGIN INSERT INTO employees (user_id, employee_code, department, designation, joining_date)
            VALUES ('.$existing->user_id.", 'EMP-0000000000FF', 'Fixture', 'Fixture', '2020-01-01'); END");

        try {
            $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']));
            $this->fail('Expected the unrelated uniqueness violation.');
        } catch (UniqueConstraintViolationException $failure) {
            $this->assertSame(['23000', 19, 'UNIQUE constraint failed: employees.user_id'], $failure->errorInfo);
        }

        $this->assertModelExists($existing);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('employees', 1);
        $this->assertCleanConnection();

        DB::unprepared('DROP TRIGGER fixture_reject_owner');
        $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']));
        $this->assertDatabaseCount('employees', 2);
    }

    public function test_foreign_key_failure_does_not_retry_or_leave_an_orphan(): void
    {
        DB::unprepared("CREATE TRIGGER fixture_invalid_owner BEFORE INSERT ON employees
            BEGIN INSERT INTO employees (user_id, employee_code, department, designation, joining_date)
            VALUES (999, 'EMP-0000000000FF', 'Fixture', 'Fixture', '2020-01-01'); END");

        try {
            $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']));
            $this->fail('Expected the foreign key violation.');
        } catch (QueryException $failure) {
            $this->assertNotInstanceOf(UniqueConstraintViolationException::class, $failure);
            $this->assertSame(['23000', 19, 'FOREIGN KEY constraint failed'], $failure->errorInfo);
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
        $this->assertCleanConnection();
    }

    public function test_failed_user_insert_creates_no_profile_and_the_connection_can_be_reused(): void
    {
        DB::unprepared("CREATE TRIGGER fixture_reject_user BEFORE INSERT ON users
            BEGIN SELECT RAISE(ABORT, 'fixture user rejected'); END");

        try {
            $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']));
            $this->fail('Expected the user insert to fail.');
        } catch (QueryException $failure) {
            $this->assertStringContainsString('fixture user rejected', $failure->errorInfo[2]);
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
        $this->assertCleanConnection();

        DB::unprepared('DROP TRIGGER fixture_reject_user');
        $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']));
        $this->assertDatabaseCount('employees', 1);
    }

    public function test_refuses_to_join_an_existing_transaction_without_rolling_it_back(): void
    {
        DB::beginTransaction();

        try {
            $this->createAccount($this->serviceWithCodes([]));
            $this->fail('Expected caller-owned transactions to be rejected.');
        } catch (LogicException) {
            $this->assertSame(1, DB::transactionLevel());
            $this->assertTrue(DB::connection()->getPdo()->inTransaction());
        } finally {
            DB::rollBack();
        }
    }

    public function test_busy_commit_rolls_back_without_retrying_and_the_connection_is_reusable(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zylu-account-commit-');
        config(['database.connections.account_commit_test' => [
            'driver' => 'sqlite',
            'database' => $path,
            'foreign_key_constraints' => true,
            'busy_timeout' => 40,
        ]]);
        DB::setDefaultConnection('account_commit_test');

        try {
            $this->assertSame($path, DB::connection()->getDatabaseName());
            $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
            $this->assertSame('delete', DB::scalar('PRAGMA journal_mode'));

            $reader = new PDO('sqlite:'.$path);
            $reader->beginTransaction();
            $reader->query('SELECT COUNT(*) FROM users')->fetchColumn();
            try {
                $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']));
                $this->fail('Expected the independent reader to block the commit.');
            } catch (PDOException $failure) {
                $this->assertNotInstanceOf(QueryException::class, $failure);
                $this->assertSame(5, $failure->errorInfo[1]);
                $this->assertCleanConnection();
            } finally {
                $reader->rollBack();
            }

            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('employees', 0);
            $this->createAccount($this->serviceWithCodes(['EMP-0123456789AB']));
            $this->assertDatabaseCount('employees', 1);
        } finally {
            unset($reader);
            DB::purge('account_commit_test');
            unlink($path);
        }
    }

    private function serviceWithCodes(array $codes): EmployeeAccountService
    {
        $generator = Mockery::mock(EmployeeCodeGenerator::class);
        if ($codes === []) {
            $generator->shouldNotReceive('generate');
        } else {
            $generator->shouldReceive('generate')->times(count($codes))->andReturn(...$codes);
        }

        return new EmployeeAccountService($generator);
    }

    private function createAccount(EmployeeAccountService $service, string $email = 'service@example.test'): User
    {
        return $service->create('Service Fixture', $email, 'Engineering', 'Developer', '2020-02-29', ' fixture-password ');
    }

    private function assertCleanConnection(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }
}
