<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeeEndpointsTest extends TestCase
{
    private const DIRECTORY = '/api/v1/employees';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/zylu-employee-test-'.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        config([
            'auth_rate_limit.directory' => $this->directory.'/rate',
            'database.connections.employee_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
            ],
            'logging.default' => 'employee_test',
            'logging.channels.employee_test' => ['driver' => 'single', 'path' => $this->directory.'/app.log'],
        ]);
        DB::setDefaultConnection('employee_test');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->travelTo(now('UTC')->setDate(2026, 12, 9)->startOfDay());
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            File::deleteDirectory($this->directory);
        }

        parent::tearDown();
    }

    public function test_directory_and_detail_only_expose_sorted_non_deleted_employee_resources(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->withToken($admin->createToken('fixture')->plainTextToken)
            ->getJson(self::DIRECTORY)->assertExactJson(['data' => []]);
        $boundary = Employee::factory()->create(['employee_code' => 'EMP-B', 'joining_date' => '2021-12-09']);
        $long = Employee::factory()->create(['employee_code' => 'EMP-A', 'joining_date' => '2021-12-08']);
        $inactive = Employee::factory()->inactive()->create(['employee_code' => 'EMP-C', 'joining_date' => '2018-06-08']);
        $deleted = Employee::factory()->create();
        $deleted->delete();
        $this->withToken($boundary->user->createToken('fixture')->plainTextToken);
        $this->getJson(self::DIRECTORY)->assertExactJson(['data' => [
            $this->resource($long, 5, 0, true),
            $this->resource($boundary, 5, 0, false),
            $this->resource($inactive, 8, 6, false),
        ]]);
        $this->getJson(self::DIRECTORY.'/'.$inactive->id)->assertExactJson(['data' => $this->resource($inactive, 8, 6, false)]);
        $this->get(self::DIRECTORY.'/'.$deleted->id)->assertNotFound()->assertExactJson(['message' => 'Not Found.']);
        $this->getJson(self::DIRECTORY.'/99999')->assertNotFound();
        $this->getJson(self::DIRECTORY.'/invalid')->assertNotFound();
    }

    public function test_every_employee_route_requires_a_persisted_bearer(): void
    {
        foreach (['GET', 'POST'] as $method) {
            $this->json($method, self::DIRECTORY)->assertUnauthorized();
        }
        foreach (['GET', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, self::DIRECTORY.'/1')->assertUnauthorized();
        }
    }

    public function test_admin_creation_validates_and_persists_a_complete_employee_account(): void
    {
        $employee = Employee::factory()->create();
        $this->withToken($employee->user->createToken('fixture')->plainTextToken)
            ->postJson(self::DIRECTORY, $this->creation())->assertForbidden();
        $admin = User::factory()->superAdmin()->create();
        $this->withToken($admin->createToken('fixture')->plainTextToken);
        $this->postJson(self::DIRECTORY, $this->creation(['role' => 'super_admin']))->assertForbidden();
        $this->postJson(self::DIRECTORY, $this->creation(['is_active' => 'false']))->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');
        $this->postJson(self::DIRECTORY, $this->creation(['joining_date' => '2026-12-10']))->assertUnprocessable()
            ->assertJsonValidationErrors('joining_date');
        $this->postJson(self::DIRECTORY, $this->creation(['joining_date' => '2025-02-29']))->assertUnprocessable()
            ->assertJsonValidationErrors('joining_date');
        $response = $this->postJson(self::DIRECTORY, $this->creation(['is_active' => false]))->assertCreated();
        $user = User::query()->where('email', 'new.employee@example.test')->firstOrFail();
        $created = $user->employee;
        $this->assertTrue(Hash::check(' Exact Fixture Password ', $user->password));
        $this->assertSame('employee', $user->role->value);
        $this->assertFalse($created->is_active);
        $this->assertMatchesRegularExpression('/^EMP-[0-9A-F]{12}$/', $created->employee_code);
        $response->assertExactJson(['data' => $this->resource($created, 8, 0, false)]);
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->postJson(self::DIRECTORY, $this->creation())->assertUnprocessable()->assertJsonValidationErrors('email');
        DB::unprepared("CREATE TRIGGER fail_profile BEFORE INSERT ON employees BEGIN SELECT RAISE(ABORT, 'profile-private'); END");
        $this->postJson(self::DIRECTORY, $this->creation(['email' => 'rollback@example.test']))
            ->assertInternalServerError()->assertExactJson(['message' => 'An unexpected error occurred.']);
        $this->assertDatabaseMissing('users', ['email' => 'rollback@example.test']);
        $this->assertDatabaseCount('employees', 2);
        $log = file_get_contents($this->directory.'/app.log');
        foreach (['profile-private', ' Exact Fixture Password ', 'rollback@example.test'] as $secret) {
            $this->assertFalse(str_contains($log, $secret));
        }
    }

    public function test_owner_and_admin_can_edit_only_their_allowed_fields(): void
    {
        $employee = Employee::factory()->create(['joining_date' => '2025-12-09']);
        $other = Employee::factory()->create();
        $other->delete();
        $target = self::DIRECTORY.'/'.$employee->id;
        $this->withToken($employee->user->createToken('fixture')->plainTextToken);
        $before = $employee->user->name;
        $another = Employee::factory()->create();
        $anotherName = $another->user->name;
        $this->patchJson(self::DIRECTORY.'/'.$another->id, ['name' => 'Different'])->assertForbidden();
        $this->assertSame($anotherName, $another->user->fresh()->name);
        foreach (['is_active', 'department', 'designation', 'joining_date', 'role', 'employee_code', 'password'] as $field) {
            $this->patchJson($target, ['name' => 'Forbidden', $field => null])->assertForbidden();
        }
        $this->deleteJson($target)->assertForbidden();
        $this->deleteJson(self::DIRECTORY.'/99999')->assertForbidden();
        $this->assertSame($before, $employee->user->fresh()->name);
        $this->assertTrue($employee->fresh()->is_active);
        $this->assertNull($employee->fresh()->deleted_at);
        $this->call('PATCH', $target, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $this->defaultHeaders['Authorization']], '{}')
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->patchJson($target, ['unknown' => 'fixture'])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->patchJson($target, ['name' => 'Conflict', 'email' => strtoupper($other->user->email)])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame($before, $employee->user->fresh()->name);
        $this->patchJson($target, ['email' => ' '.strtoupper($employee->user->email).' '])->assertOk();
        $this->patchJson($target, ['name' => ' New Name ', 'email' => ' EDITED@EXAMPLE.TEST '])
            ->assertOk()->assertJsonPath('data.name', 'New Name')->assertJsonPath('data.email', 'edited@example.test')
            ->assertJsonPath('data.joining_date', '2025-12-09');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.email', 'edited@example.test');
        $admin = User::factory()->superAdmin()->create();
        $this->withToken($admin->createToken('fixture')->plainTextToken);
        foreach (['2026-12-10', '2025-02-29'] as $date) {
            $this->patchJson($target, ['joining_date' => $date])->assertUnprocessable()->assertJsonValidationErrors('joining_date');
        }
        $this->patchJson($target, ['is_active' => 1])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->patchJson($target, ['joining_date' => '2018-12-09', 'department' => ' Finance ', 'designation' => 'Lead'])
            ->assertOk()->assertJsonPath('data.is_long_serving', true)->assertJsonPath('data.department', 'Finance')
            ->assertJsonPath('data.designation', 'Lead')->assertJsonPath('data.employee_code', $employee->employee_code);
    }

    public function test_deactivation_reactivation_and_soft_deletion_revoke_all_target_tokens(): void
    {
        $employee = Employee::factory()->create(['joining_date' => '2018-12-09']);
        $target = self::DIRECTORY.'/'.$employee->id;
        $tokens = [$employee->user->createToken('first')->plainTextToken, $employee->user->createToken('second')->plainTextToken];
        $admin = User::factory()->superAdmin()->create()->createToken('admin')->plainTextToken;
        $this->withToken($admin)->patchJson($target, ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_long_serving', false);
        $this->getJson($target)->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson(self::DIRECTORY)->assertJsonPath('data.0.id', $employee->id);
        foreach ($tokens as $token) {
            $this->withToken($token)->getJson($target)->assertUnauthorized();
        }
        $this->assertSame(0, $employee->user->tokens()->count());
        $this->withoutToken()->postJson('/api/v1/auth/login', $this->credentials($employee))->assertUnauthorized();
        $this->withToken($admin)->patchJson($target, ['is_active' => true])->assertOk()->assertJsonPath('data.is_long_serving', true);
        $this->withToken($tokens[0])->getJson($target)->assertUnauthorized();
        $fresh = $this->withoutToken()->postJson('/api/v1/auth/login', $this->credentials($employee))
            ->assertOk()->json('data.access_token');
        $this->withToken($fresh)->getJson($target)->assertOk();
        $employee->user->createToken('extra');
        $this->withToken($admin)->deleteJson($target)->assertNoContent();
        $this->assertSoftDeleted($employee);
        $this->assertFalse(Employee::withTrashed()->findOrFail($employee->id)->is_active);
        $this->assertDatabaseHas('employees', ['id' => $employee->id, 'employee_code' => $employee->employee_code]);
        $this->assertDatabaseHas('users', ['id' => $employee->user_id, 'email' => $employee->user->email]);
        $this->assertSame(0, $employee->user->tokens()->count());
        $this->getJson(self::DIRECTORY)->assertExactJson(['data' => []]);
        $this->getJson($target)->assertNotFound();
        $this->deleteJson($target)->assertNotFound();
        $this->patchJson($target, ['name' => 'Missing'])->assertNotFound();
        $this->postJson(self::DIRECTORY, $this->creation(['email' => strtoupper($employee->user->email)]))
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->withToken($fresh)->getJson(self::DIRECTORY)->assertUnauthorized();
        $this->withoutToken()->postJson('/api/v1/auth/login', $this->credentials($employee))->assertUnauthorized();
    }

    public function test_token_revocation_failure_rolls_back_deactivation_and_deletion(): void
    {
        $employee = Employee::factory()->create();
        $admin = User::factory()->superAdmin()->create()->createToken('admin')->plainTextToken;
        $token = $employee->user->createToken('fixture')->plainTextToken;
        $target = self::DIRECTORY.'/'.$employee->id;
        DB::unprepared("CREATE TRIGGER fail_revocation BEFORE DELETE ON personal_access_tokens BEGIN SELECT RAISE(ABORT, 'revocation-private'); END");
        $this->withToken($admin)->patchJson($target, ['name' => 'Rollback marker', 'is_active' => false])
            ->assertInternalServerError()->assertExactJson(['message' => 'An unexpected error occurred.']);
        $this->deleteJson($target)->assertInternalServerError()->assertExactJson(['message' => 'An unexpected error occurred.']);
        $this->assertTrue($employee->fresh()->is_active);
        $this->assertNull($employee->fresh()->deleted_at);
        $this->assertSame($employee->user->name, $employee->user->fresh()->name);
        $this->assertSame(1, $employee->user->tokens()->count());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->withToken($token)->getJson($target)->assertOk();
        $log = file_get_contents($this->directory.'/app.log');
        foreach ([$token, $admin, 'revocation-private', 'Rollback marker'] as $secret) {
            $this->assertFalse(str_contains($log, $secret));
        }
    }

    private function resource(Employee $employee, int $years, int $months, bool $eligible): array
    {
        return [
            'id' => $employee->id, 'employee_code' => $employee->employee_code,
            'name' => $employee->user->name, 'email' => $employee->user->email,
            'department' => $employee->department, 'designation' => $employee->designation,
            'joining_date' => $employee->joining_date->toDateString(), 'is_active' => $employee->is_active,
            'tenure_years' => $years, 'tenure_months' => $months, 'is_long_serving' => $eligible,
        ];
    }

    private function credentials(Employee $employee): array
    {
        return ['email' => $employee->user->email, 'password' => 'password'];
    }

    private function creation(array $changes = []): array
    {
        return array_replace([
            'name' => 'New Employee', 'email' => ' New.Employee@EXAMPLE.TEST ', 'department' => 'Engineering',
            'designation' => 'Developer', 'joining_date' => '2018-12-09',
            'password' => ' Exact Fixture Password ', 'password_confirmation' => ' Exact Fixture Password ',
        ], $changes);
    }
}
