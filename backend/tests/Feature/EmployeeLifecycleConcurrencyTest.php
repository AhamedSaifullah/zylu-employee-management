<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class EmployeeLifecycleConcurrencyTest extends TestCase
{
    private string $directory;

    /** @var list<Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = $directory = sys_get_temp_dir().'/zylu-lifecycle-'.bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        touch($directory.'/database.sqlite');
        config([
            'database.connections.lifecycle_test' => [
                'driver' => 'sqlite', 'database' => $directory.'/database.sqlite', 'foreign_key_constraints' => true,
            ],
            'auth_rate_limit.directory' => $directory.'/rate',
        ]);
        DB::setDefaultConnection('lifecycle_test');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->stop();
        }
        DB::purge('lifecycle_test');
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_a_request_authorized_before_deactivation_can_finish(): void
    {
        $employee = Employee::factory()->create();
        $bearer = $employee->user->createToken('employee')->plainTextToken;
        $admin = User::factory()->superAdmin()->create()->createToken('admin')->plainTextToken;
        $worker = $this->start($this->directory, [
            'path' => '/api/v1/employees', 'method' => 'GET', 'authorization' => 'Bearer '.$bearer,
            'body' => null, 'pause_after_authorization' => true,
        ], true);
        $this->awaitSignal($worker, $this->directory.'/authorized');
        $this->withToken($admin)->patchJson('/api/v1/employees/'.$employee->id, ['is_active' => false])->assertOk();
        touch($this->directory.'/release');
        $this->assertSame(0, $worker->wait());
        $result = json_decode(file_get_contents($this->directory.'/first.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(200, $result['status']);
        $this->withToken($bearer)->getJson('/api/v1/employees')->assertUnauthorized();
    }

    #[DataProvider('orderings')]
    public function test_lifecycle_and_login_serialize_across_processes(string $method, bool $loginFirst): void
    {
        $directory = $this->directory;
        $employee = Employee::factory()->create();
        $admin = User::factory()->superAdmin()->create()->createToken('admin')->plainTextToken;
        $old = $employee->user->createToken('already-issued')->plainTextToken;
        $path = '/api/v1/employees/'.$employee->id;
        $credentials = ['email' => $employee->user->email, 'password' => 'password'];
        $login = ['path' => '/api/v1/auth/login', 'method' => 'POST', 'authorization' => '', 'body' => $credentials];
        $lifecycle = ['path' => $path, 'method' => $method, 'authorization' => 'Bearer '.$admin, 'body' => ['is_active' => false]];
        $status = $method === 'DELETE' ? 204 : 200;

        $first = $this->start($directory, $loginFirst ? $login : $lifecycle, true);
        $this->awaitSignal($first, $directory.'/reserved');
        $second = $this->start($directory, $loginFirst ? $lifecycle : $login, false);
        $this->awaitSignal($second, $directory.'/contended');
        touch($directory.'/release');

        $this->assertSame(0, $first->wait());
        $this->assertSame(0, $second->wait());
        $firstResult = json_decode(file_get_contents($directory.'/first.json'), true, flags: JSON_THROW_ON_ERROR);
        $secondResult = json_decode(file_get_contents($directory.'/second.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($loginFirst ? 200 : $status, $firstResult['status']);
        $this->assertSame($loginFirst ? $status : 401, $secondResult['status']);
        $this->assertTrue($firstResult['idle']);
        $this->assertTrue($secondResult['idle']);
        $current = Employee::withTrashed()->findOrFail($employee->id);
        $this->assertFalse($current->is_active);
        $this->assertSame($method === 'DELETE', $current->trashed());
        $this->assertSame(0, $employee->user->tokens()->count());

        $revoked = [$old];
        if ($loginFirst) {
            $this->assertArrayHasKey('bearer', $firstResult);
            $revoked[] = $firstResult['bearer'];
        }
        foreach ($revoked as $token) {
            $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
        }
        if ($method === 'PATCH') {
            $this->withToken($admin)->patchJson($path, ['is_active' => true])->assertOk();
            foreach ($revoked as $token) {
                $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
            }
            $this->withoutToken()->postJson('/api/v1/auth/login', $credentials)->assertOk();
        }
    }

    public static function orderings(): array
    {
        return [
            'login before deactivation' => ['PATCH', true],
            'deactivation before login' => ['PATCH', false],
            'login before deletion' => ['DELETE', true],
            'deletion before login' => ['DELETE', false],
        ];
    }

    private function start(string $directory, array $request, bool $first): Process
    {
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/employee-lifecycle-worker.php')], base_path());
        $worker->setInput(json_encode([...$request, 'directory' => $directory, 'first' => $first], JSON_THROW_ON_ERROR));
        $worker->setTimeout(15);
        $worker->start();
        $this->workers[] = $worker;

        return $worker;
    }

    private function awaitSignal(Process $worker, string $signal): void
    {
        $deadline = microtime(true) + 8;
        while (! is_file($signal)) {
            if (! $worker->isRunning() || microtime(true) >= $deadline) {
                $this->fail('Lifecycle worker did not signal '.basename($signal).'.');
            }
            usleep(1000);
        }
    }
}
