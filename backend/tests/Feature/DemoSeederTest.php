<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use App\Services\TenureService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\EmployeeSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.demo_seed_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('demo_seed_test');

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    #[DataProvider('referenceDates')]
    public function test_seeds_synthetic_accounts_and_verified_boundaries(string $referenceDate, array $anniversaries): void
    {
        $reference = CarbonImmutable::parse($referenceDate, 'UTC');
        CarbonImmutable::setTestNow($reference);
        $this->seed();

        $users = User::all();
        $employees = Employee::with('user')->orderBy('employee_code')->get();
        $admins = $users->where('role', UserRole::SuperAdmin);
        $this->assertCount(13, $users);
        $this->assertCount(1, $admins);
        $this->assertSame('admin@example.test', $admins->first()->email);
        $this->assertFalse($admins->first()->employee()->withTrashed()->exists());
        $this->assertCount(12, $employees);
        $this->assertCount(9, $employees->where('is_active', true));
        $this->assertCount(3, $employees->where('is_active', false));
        $this->assertCount(13, $users->pluck('email')->unique());
        $this->assertCount(12, $employees->pluck('employee_code')->unique());
        $this->assertSame([
            'Engineering' => 3,
            'Finance' => 3,
            'HR' => 3,
            'Operations' => 3,
        ], $employees->countBy('department')->sortKeys()->all());

        foreach ($users as $user) {
            $this->assertMatchesRegularExpression('/^[a-z0-9]+@example\.test$/', $user->email);
            $this->assertTrue(Hash::check(DatabaseSeeder::DEMO_PASSWORD, $user->password));
        }

        $tenure = new TenureService;
        $expectedYears = [8, 7, 6, 5, 5, 4, 3, 1, 0, 9, 5, 2];
        if ($referenceDate === '2028-02-29') {
            $expectedYears[4] = $expectedYears[10] = 4;
        }

        foreach ($employees as $index => $employee) {
            $this->assertSame(UserRole::Employee, $employee->user->role);
            $this->assertSame($index < 9, $employee->is_active);
            $this->assertMatchesRegularExpression('/^EMP-[0-9A-F]{12}$/', $employee->employee_code);
            $result = $tenure->calculate($employee->joining_date, $employee->is_active, $reference);
            $this->assertSame($index < 4, $result['is_long_serving']);
            $this->assertSame($expectedYears[$index], $result['tenure_years']);
        }

        foreach ([3, 4, 5, 10] as $index) {
            $this->assertSame(
                $anniversaries[$index],
                $tenure->fifthAnniversary($employees[$index]->joining_date)->toDateString(),
            );
        }

        $this->assertSame($referenceDate, $employees[8]->joining_date->toDateString());
    }

    public static function referenceDates(): array
    {
        return [
            'ordinary date' => ['2026-12-08', [3 => '2026-12-07', 4 => '2026-12-08', 5 => '2026-12-09', 10 => '2026-12-08']],
            'before leap day' => ['2028-02-28', [3 => '2028-02-27', 4 => '2028-02-28', 5 => '2028-03-01', 10 => '2028-02-28']],
            'on leap day' => ['2028-02-29', [3 => '2028-02-28', 4 => '2028-03-01', 5 => '2028-03-01', 10 => '2028-03-01']],
            'after leap day' => ['2028-03-01', [3 => '2028-02-28', 4 => '2028-03-01', 5 => '2028-03-02', 10 => '2028-03-01']],
        ];
    }

    public function test_reseeding_preserves_changes_passwords_and_soft_deletion(): void
    {
        $this->seed();

        $kept = Employee::query()->orderBy('employee_code')->firstOrFail();
        $removed = Employee::query()->orderByDesc('employee_code')->firstOrFail();
        $admin = User::query()->where('role', UserRole::SuperAdmin)->firstOrFail();
        $editedJoiningDate = '2017-06-15';
        $this->assertNotSame($editedJoiningDate, $kept->getRawOriginal('joining_date'));
        $kept->update([
            'department' => 'Support',
            'designation' => 'Team Lead',
            'is_active' => false,
            'joining_date' => $editedJoiningDate,
        ]);
        $kept->user->update(['name' => 'Updated Demo Employee', 'password' => 'changed-fixture-password']);
        $admin->update(['password' => 'changed-admin-fixture-password']);
        $employeeHash = $kept->user->password;
        $adminHash = $admin->password;
        $removed->delete();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01', 'UTC'));
        $this->seed();

        $this->assertDatabaseCount('users', 13);
        $this->assertDatabaseCount('employees', 12);
        $this->assertSame(11, Employee::count());
        $this->assertSoftDeleted($removed);
        $this->assertSame('Support', $kept->refresh()->department);
        $this->assertSame('Team Lead', $kept->designation);
        $this->assertFalse($kept->is_active);
        $this->assertSame($editedJoiningDate, $kept->getRawOriginal('joining_date'));
        $this->assertSame('Updated Demo Employee', $kept->user->name);
        $this->assertSame($employeeHash, $kept->user->password);
        $this->assertSame($adminHash, $admin->refresh()->password);
    }

    public function test_reseeding_rejects_an_edited_fixture_email_without_changing_records(): void
    {
        $this->seed();

        $user = User::query()->where('email', 'employee02@example.test')->firstOrFail();
        $employee = $user->employee()->firstOrFail();
        $editedEmail = 'edited-employee02@example.test';
        $user->update(['email' => $editedEmail]);
        $usersBefore = DB::table('users')->orderBy('id')->get()->toJson();
        $employeesBefore = DB::table('employees')->orderBy('id')->get()->toJson();

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('Expected reseeding to reject the changed fixture email.');
        } catch (LogicException $exception) {
            $this->assertSame('Demonstration employee identity EMP-000000000002 is already in use.', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 13);
        $this->assertDatabaseCount('employees', 12);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => $editedEmail,
            'role' => UserRole::Employee->value,
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'employee02@example.test']);
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'user_id' => $user->id,
            'employee_code' => 'EMP-000000000002',
        ]);
        $this->assertTrue($usersBefore === DB::table('users')->orderBy('id')->get()->toJson(), 'User records changed.');
        $this->assertSame($employeesBefore, DB::table('employees')->orderBy('id')->get()->toJson());
    }

    public function test_reseeding_rejects_mismatched_fixture_ownership_and_rolls_back_earlier_inserts(): void
    {
        $fixtureUser = User::factory()->create(['email' => 'employee02@example.test'])->refresh();
        $otherUser = User::factory()->create(['email' => 'fixture-owner@example.test'])->refresh();
        $employee = Employee::factory()->for($otherUser)->create(['employee_code' => 'EMP-000000000002'])->refresh();

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('Expected reseeding to reject the fixture ownership mismatch.');
        } catch (LogicException $exception) {
            $this->assertSame('Demonstration employee identity EMP-000000000002 is already in use.', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('employees', 1);
        $this->assertTrue($fixtureUser->getRawOriginal() === $fixtureUser->fresh()->getRawOriginal(), 'Fixture user changed.');
        $this->assertTrue($otherUser->getRawOriginal() === $otherUser->fresh()->getRawOriginal(), 'Profile owner changed.');
        $this->assertSame($employee->getRawOriginal(), $employee->fresh()->getRawOriginal());
        $this->assertDatabaseMissing('users', ['email' => 'admin@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'employee01@example.test']);
        $this->assertDatabaseMissing('employees', ['employee_code' => 'EMP-000000000001']);
    }

    #[DataProvider('conflicts')]
    public function test_identity_conflicts_leave_existing_data_untouched(string $conflict): void
    {
        $user = match ($conflict) {
            'admin role' => User::factory()->create(['email' => 'admin@example.test']),
            'employee role' => User::factory()->superAdmin()->create(['email' => 'employee02@example.test']),
            'employee email' => User::factory()->create(['email' => 'Employee02@example.test']),
            'employee code' => User::factory()->create(),
        };
        if ($conflict === 'employee code') {
            Employee::factory()->for($user)->create(['employee_code' => 'EMP-000000000002'])->delete();
        }

        try {
            $this->seed();
            $this->fail('Expected the fixture identity conflict to be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('identity', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('employees', $conflict === 'employee code' ? 1 : 0);
        $this->assertSame($user->role, $user->fresh()->role);
        $this->assertSame($user->email, $user->fresh()->email);
    }

    public static function conflicts(): array
    {
        return [
            ['admin role'],
            ['employee role'],
            ['employee email'],
            ['employee code'],
        ];
    }

    public function test_failed_profile_insert_rolls_back_account_creation(): void
    {
        DB::unprepared("CREATE TRIGGER fail_fixture BEFORE INSERT ON employees
            WHEN NEW.employee_code = 'EMP-000000000002'
            BEGIN SELECT RAISE(ABORT, 'fixture profile rejected'); END");

        try {
            $this->seed(EmployeeSeeder::class);
            $this->fail('Expected the profile insert to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('fixture profile rejected', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_failed_user_insert_reports_a_sanitized_error(): void
    {
        DB::unprepared("CREATE TRIGGER fail_fixture_user BEFORE INSERT ON users
            WHEN NEW.email = 'employee02@example.test'
            BEGIN SELECT RAISE(ABORT, 'fixture user rejected'); END");

        try {
            $this->seed();
            $this->fail('Expected the user insert to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not create the demonstration account.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
    }

    #[DataProvider('demoSeeders')]
    public function test_demo_seeders_refuse_production(string $seeder): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        try {
            Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
            $this->fail('Expected seeding to refuse production.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('local or testing', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('employees', 0);
    }

    public static function demoSeeders(): array
    {
        return [
            [DatabaseSeeder::class],
            [SuperAdminSeeder::class],
            [EmployeeSeeder::class],
        ];
    }
}
