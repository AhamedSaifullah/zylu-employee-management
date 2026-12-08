<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeePersistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.phase31' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]]);
        DB::setDefaultConnection('phase31');

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
    }

    public function test_fresh_schema_has_the_expected_columns_and_indexes(): void
    {
        $this->migrate();

        $this->assertSame([
            'id', 'name', 'email', 'email_verified_at', 'password', 'remember_token',
            'created_at', 'updated_at', 'role',
        ], Schema::getColumnListing('users'));
        $this->assertSame([
            'id', 'user_id', 'employee_code', 'department', 'designation', 'joining_date',
            'is_active', 'created_at', 'updated_at', 'deleted_at',
        ], Schema::getColumnListing('employees'));
        $this->assertTrue(Schema::hasIndex('users', ['email'], 'unique'));
        $this->assertTrue(Schema::hasIndex('employees', ['user_id'], 'unique'));
        $this->assertTrue(Schema::hasIndex('employees', ['employee_code'], 'unique'));

        $foreignKeys = Schema::getForeignKeys('employees');
        $this->assertCount(1, $foreignKeys);
        $this->assertSame(['user_id'], $foreignKeys[0]['columns']);
        $this->assertSame('users', $foreignKeys[0]['foreign_table']);
        $this->assertSame(['id'], $foreignKeys[0]['foreign_columns']);
        $this->assertSame('restrict', $foreignKeys[0]['on_delete']);
    }

    public function test_scaffold_upgrade_rollback_and_reapplication_preserve_existing_users(): void
    {
        $this->migrate(['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/0001_01_01_000001_create_cache_table.php',
            'database/migrations/0001_01_01_000002_create_jobs_table.php',
        ]]);
        $this->assertFalse(Schema::hasColumn('users', 'role'));
        $this->assertFalse(Schema::hasTable('employees'));

        $legacyUser = [
            'name' => 'Scaffold Fixture',
            'email' => 'scaffold@example.com',
            'password' => Hash::make('fixture-password'),
        ];
        $id = DB::table('users')->insertGetId($legacyUser);

        $this->migrate();
        $this->assertDatabaseHas('users', $legacyUser + ['id' => $id, 'role' => 'employee']);
        $this->assertTrue(Schema::hasTable('employees'));

        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]), Artisan::output());
        $this->assertDatabaseHas('users', $legacyUser + ['id' => $id]);
        $this->assertFalse(Schema::hasColumn('users', 'role'));
        $this->assertFalse(Schema::hasTable('employees'));

        $this->migrate();
        $this->assertDatabaseHas('users', $legacyUser + ['id' => $id, 'role' => 'employee']);
        $this->assertTrue(Schema::hasTable('employees'));
        $this->assertTrue(Schema::hasIndex('users', ['email'], 'unique'));
    }

    public function test_database_defaults_apply_to_direct_inserts(): void
    {
        $this->migrate();

        $user = User::factory()->raw();
        unset($user['role']);
        $userId = DB::table('users')->insertGetId($user);
        $employee = Employee::factory()->for(User::findOrFail($userId))->raw();
        unset($employee['is_active']);
        $employeeId = DB::table('employees')->insertGetId($employee);

        $this->assertSame(UserRole::Employee, User::findOrFail($userId)->role);
        $this->assertTrue(Employee::findOrFail($employeeId)->is_active);
    }

    public function test_factory_states_relationships_and_casts(): void
    {
        $this->migrate();

        $admin = User::factory()->superAdmin()->create()->refresh();
        $employee = Employee::factory()->inactive()->create(['joining_date' => '2020-02-29'])->refresh();
        $activeEmployee = Employee::factory()->inactive()->active()->create()->refresh();

        $this->assertSame(UserRole::SuperAdmin, $admin->role);
        $this->assertNull($admin->employee);
        $this->assertSame(UserRole::Employee, $employee->user->role);
        $this->assertSame(UserRole::Employee, $activeEmployee->user->role);
        $this->assertTrue($employee->user->employee->is($employee));
        $this->assertTrue($employee->user()->firstOrFail()->is($employee->user));
        $this->assertNotSame($employee->user->email, $activeEmployee->user->email);
        $this->assertSame(strtolower($employee->user->email), $employee->user->email);
        $this->assertMatchesRegularExpression('/^EMP-[0-9A-F]{12}$/', $employee->employee_code);
        $this->assertNotSame($employee->employee_code, $activeEmployee->employee_code);
        $this->assertFalse($employee->is_active);
        $this->assertTrue($activeEmployee->is_active);
        $this->assertInstanceOf(CarbonImmutable::class, $employee->joining_date);
        $this->assertSame('2020-02-29', $employee->getRawOriginal('joining_date'));
        $this->assertSame('2020-02-29', $employee->toArray()['joining_date']);
        $this->assertTrue(Employee::query()->whereKey($employee->getKey())->exists());
    }

    public function test_model_hashes_and_hides_credentials_and_guards_identity_fields(): void
    {
        $this->migrate();

        $user = new User([
            'name' => 'Model Fixture',
            'email' => 'model@example.com',
            'password' => 'fixture-password',
        ]);
        $user->remember_token = 'fixture-remember-token';
        $user->save();

        $this->assertTrue(Hash::check('fixture-password', $user->getRawOriginal('password')));
        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
        $this->assertFalse($user->isFillable('role'));
        $employee = new Employee;
        $this->assertFalse($employee->isFillable('user_id'));
        $this->assertFalse($employee->isFillable('employee_code'));
        $this->assertFalse($employee->isFillable('deleted_at'));
    }

    public function test_mass_assignment_cannot_promote_an_employee(): void
    {
        $this->migrate();

        $user = User::factory()->create();

        $this->assertMassAssignmentPreserves($user, 'role', UserRole::SuperAdmin->value, UserRole::Employee->value);
    }

    #[DataProvider('protectedEmployeeColumns')]
    public function test_mass_assignment_preserves_protected_employee_fields(string $column): void
    {
        $this->migrate();

        $employee = Employee::factory()->create()->refresh();
        $replacement = match ($column) {
            'user_id' => User::factory()->create()->getKey(),
            'employee_code' => Employee::factory()->raw(['user_id' => $employee->user_id])['employee_code'],
            'deleted_at' => '2026-12-08 00:00:00',
        };
        $original = $employee->getRawOriginal($column);

        $this->assertNotSame($original, $replacement);
        $this->assertMassAssignmentPreserves($employee, $column, $replacement, $original);
    }

    public static function protectedEmployeeColumns(): array
    {
        return [
            'owner' => ['user_id'],
            'code' => ['employee_code'],
            'deletion timestamp' => ['deleted_at'],
        ];
    }

    public function test_soft_delete_hides_the_profile_and_retains_its_user_and_email(): void
    {
        $this->migrate();

        $employee = Employee::factory()->create();
        $user = $employee->user;
        $employee->delete();

        $this->assertNull(Employee::find($employee->id));
        $this->assertNull($user->employee()->first());
        $this->assertSoftDeleted($employee);
        $this->assertTrue(Employee::withTrashed()->findOrFail($employee->id)->trashed());
        $this->assertModelExists($user);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('UNIQUE constraint failed: users.email');
        User::factory()->create(['email' => $user->email]);
    }

    #[DataProvider('reservedEmployeeIdentifiers')]
    public function test_soft_deleted_profiles_keep_their_identifiers_reserved(string $column): void
    {
        $this->migrate();

        $employee = Employee::factory()->create();
        $employee->delete();
        $this->assertSoftDeleted($employee);

        $otherUser = User::factory()->create();
        $replacement = Employee::factory()->raw(['user_id' => $otherUser->getKey()]);
        $replacement[$column] = $employee->getRawOriginal($column);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("UNIQUE constraint failed: employees.{$column}");
        DB::table('employees')->insert($replacement);
    }

    public static function reservedEmployeeIdentifiers(): array
    {
        return [
            'employee code' => ['employee_code'],
            'user ID' => ['user_id'],
        ];
    }

    #[DataProvider('invalidEmployeeRows')]
    public function test_database_rejects_invalid_employee_rows(string $column, string $violation, string $message): void
    {
        $this->migrate();

        $existing = Employee::factory()->create();
        $row = Employee::factory()->for(User::factory()->create())->raw();
        $row[$column] = match ($violation) {
            'duplicate' => $existing->{$column},
            'missing user' => $existing->user_id + 1000,
            'null' => null,
        };

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage($message);
        DB::table('employees')->insert($row);
    }

    public static function invalidEmployeeRows(): array
    {
        return [
            'duplicate employee code' => ['employee_code', 'duplicate', 'UNIQUE constraint failed: employees.employee_code'],
            'duplicate user ID' => ['user_id', 'duplicate', 'UNIQUE constraint failed: employees.user_id'],
            'invalid user ID' => ['user_id', 'missing user', 'FOREIGN KEY constraint failed'],
            'required user ID' => ['user_id', 'null', 'NOT NULL constraint failed: employees.user_id'],
            'required employee code' => ['employee_code', 'null', 'NOT NULL constraint failed: employees.employee_code'],
            'required department' => ['department', 'null', 'NOT NULL constraint failed: employees.department'],
            'required designation' => ['designation', 'null', 'NOT NULL constraint failed: employees.designation'],
            'required joining date' => ['joining_date', 'null', 'NOT NULL constraint failed: employees.joining_date'],
            'required active status' => ['is_active', 'null', 'NOT NULL constraint failed: employees.is_active'],
        ];
    }

    public function test_database_rejects_unrecognized_roles(): void
    {
        $this->migrate();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('CHECK constraint failed');
        DB::table('users')->insert(User::factory()->raw(['role' => 'invalid_role']));
    }

    #[DataProvider('requiredUserColumns')]
    public function test_database_rejects_null_required_user_fields(string $column): void
    {
        $this->migrate();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage("NOT NULL constraint failed: users.{$column}");
        DB::table('users')->insert(User::factory()->raw([$column => null]));
    }

    public static function requiredUserColumns(): array
    {
        return [
            ['name'],
            ['email'],
            ['password'],
            ['role'],
        ];
    }

    public function test_database_restricts_hard_deletion_of_a_linked_user(): void
    {
        $this->migrate();

        $employee = Employee::factory()->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        $employee->user->delete();
    }

    private function assertMassAssignmentPreserves(Model $model, string $column, mixed $replacement, mixed $original): void
    {
        try {
            $model->update([$column => $replacement]);
        } catch (MassAssignmentException) {
            // Strict mass assignment can reject the update before it reaches the database.
        }

        $this->assertSame($original, $model->getAttributes()[$column]);
        $this->assertDatabaseHas($model->getTable(), [
            $model->getKeyName() => $model->getKey(),
            $column => $original,
        ]);
    }

    private function migrate(array $options = []): void
    {
        $this->assertSame(0, Artisan::call('migrate', $options + ['--force' => true]), Artisan::output());
    }
}
