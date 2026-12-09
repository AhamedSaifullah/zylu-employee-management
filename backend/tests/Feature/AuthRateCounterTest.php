<?php

namespace Tests\Feature;

use App\Support\AuthRateCounter;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AuthRateCounterTest extends TestCase
{
    private string $directory;

    private string $key;

    /** @var list<Process> */
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/zylu-rate-workers-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($this->directory, 0700));
        config(['auth_rate_limit.directory' => $this->directory.'/state']);
        $this->key = hash('sha256', 'shared-test-key');
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(0, SIGKILL);
            }
        }

        if (isset($this->directory)) {
            File::deleteDirectory($this->directory);
        }

        parent::tearDown();
    }

    public function test_eight_independent_workers_admit_exactly_five_requests(): void
    {
        $workers = [];
        for ($index = 0; $index < 8; $index++) {
            $workers[] = $this->startWorker('worker-'.$index, 'concurrent');
        }
        foreach (array_keys($workers) as $index) {
            $this->awaitFile('worker-'.$index.'.ready');
        }
        touch($this->directory.'/start');

        $statuses = array_count_values(array_map(fn (Process $worker) => $this->workerResult($worker)['status'], $workers));
        $this->assertSame(5, $statuses[204] ?? 0);
        $this->assertSame(3, $statuses[429] ?? 0);
        $this->assertSame(8, array_sum($statuses));
        $this->assertSame(5, $this->state()['attempts']);
    }

    public function test_stalled_owner_cannot_be_replaced_and_other_keys_stay_independent(): void
    {
        $this->admitFour();
        $lockPath = $this->directory.'/state/'.$this->key.'.lock';
        $counterPath = $this->counterPath();
        $lockInode = fileinode($lockPath);
        $counterInode = fileinode($counterPath);
        $stalled = $this->startWorker('stalled', 'stall');
        $this->awaitFile('stalled.locked');

        $this->assertSame(204, $this->workerResult($this->startWorker('different', key: hash('sha256', 'different')))['status']);
        // Hold the owner past the abandoned five-second lease.
        usleep(5_100_000);
        $rejected = $this->workerResult($this->startWorker('contender'));
        $this->assertSame(500, $rejected['status']);
        $this->assertSame('Rate admission lock timed out.', $rejected['error']);
        $this->assertGreaterThanOrEqual(950, $rejected['elapsed_ms']);
        $this->assertLessThan(2000, $rejected['elapsed_ms']);
        $this->assertSame(4, $this->state()['attempts']);

        touch($this->directory.'/stalled.resume');
        $this->assertSame(204, $this->workerResult($stalled)['status']);
        $this->assertSame(5, $this->state()['attempts']);
        $this->assertSame(429, $this->workerResult($this->startWorker('sixth'))['status']);
        $this->assertSame(5, $this->state()['attempts']);
        clearstatcache(true, $lockPath);
        clearstatcache(true, $counterPath);
        $this->assertSame($lockInode, fileinode($lockPath));
        $this->assertNotSame($counterInode, fileinode($counterPath));
    }

    public function test_terminating_an_owner_releases_the_lock_without_an_unwritten_admission(): void
    {
        $this->admitFour();
        $owner = $this->startWorker('terminated-owner', 'stall');
        $this->awaitFile('terminated-owner.locked');
        $owner->stop(0, SIGKILL);

        $this->assertFalse($owner->isRunning());
        $this->assertSame(4, $this->state()['attempts']);
        $this->assertSame(204, $this->workerResult($this->startWorker('successor'))['status']);
        $this->assertSame(5, $this->state()['attempts']);
    }

    public function test_terminating_after_persistence_does_not_refund_the_admission(): void
    {
        $this->admitFour();
        $owner = $this->startWorker('persisted-owner', 'post-commit');
        $this->awaitFile('persisted-owner.persisted');
        $owner->stop(0, SIGKILL);

        $this->assertFalse($owner->isRunning());
        $this->assertSame(429, $this->workerResult($this->startWorker('successor'))['status']);
        $this->assertSame(5, $this->state()['attempts']);
    }

    public function test_corrupt_state_fails_closed_and_releases_the_lock(): void
    {
        $this->admitFour();
        $path = $this->counterPath();
        $valid = file_get_contents($path);
        file_put_contents($path, '{"expires_at":"bad","attempts":4}');

        $rejected = $this->workerResult($this->startWorker('corrupt'));
        $this->assertSame(500, $rejected['status']);
        $this->assertSame('Rate admission counter is invalid.', $rejected['error']);
        $this->assertSame('{"expires_at":"bad","attempts":4}', file_get_contents($path));

        file_put_contents($path, $valid);
        $this->assertSame(204, $this->workerResult($this->startWorker('repaired'))['status']);
        $this->assertSame(5, $this->state()['attempts']);
    }

    public function test_a_short_write_fails_closed_without_replacing_the_counter(): void
    {
        $this->admitFour();
        $before = file_get_contents($this->counterPath());

        $rejected = $this->workerResult($this->startWorker('short', 'short-write'));
        $this->assertSame(500, $rejected['status']);
        $this->assertSame('Could not persist the rate admission counter.', $rejected['error']);
        $this->assertSame($before, file_get_contents($this->counterPath()));
        $this->assertSame([], glob($this->directory.'/state/counter-*'));
        $this->assertSame(204, $this->workerResult($this->startWorker('successor'))['status']);
        $this->assertSame(5, $this->state()['attempts']);
    }

    public function test_a_failed_rename_fails_closed_and_cleans_up_the_temporary_file(): void
    {
        $this->admitFour();
        $original = $this->counterPath().'.original';
        $worker = $this->startWorker('blocked-rename', 'stall');
        $this->awaitFile('blocked-rename.locked');
        $this->assertTrue(rename($this->counterPath(), $original));
        $this->assertTrue(mkdir($this->counterPath(), 0700));
        touch($this->directory.'/blocked-rename.resume');

        $rejected = $this->workerResult($worker);
        $this->assertSame(500, $rejected['status']);
        $this->assertSame('Could not replace the rate admission counter.', $rejected['error']);
        $this->assertDirectoryExists($this->counterPath());
        $this->assertSame([], glob($this->directory.'/state/counter-*'));
        $this->assertTrue(rmdir($this->counterPath()));
        $this->assertTrue(rename($original, $this->counterPath()));
        $this->assertSame(204, $this->workerResult($this->startWorker('successor'))['status']);
        $this->assertSame(5, $this->state()['attempts']);
    }

    public function test_initial_publication_never_overwrites_an_existing_counter(): void
    {
        $worker = $this->startWorker('initial-publication', 'stall');
        $this->awaitFile('initial-publication.locked');
        $state = json_encode(['expires_at' => time() + 60, 'attempts' => 3], JSON_THROW_ON_ERROR);
        file_put_contents($this->counterPath(), $state);
        touch($this->directory.'/initial-publication.resume');

        $rejected = $this->workerResult($worker);
        $this->assertSame(500, $rejected['status']);
        $this->assertSame('Could not replace the rate admission counter.', $rejected['error']);
        $this->assertSame($state, file_get_contents($this->counterPath()));
        $this->assertSame([], glob($this->directory.'/state/counter-*'));
    }

    private function startWorker(string $id, string $mode = 'admit', ?string $key = null): Process
    {
        $worker = new Process([
            PHP_BINARY, __DIR__.'/../Fixtures/auth-rate-worker.php',
            $this->directory, $key ?? $this->key, $id, $mode,
        ], timeout: 15);
        $worker->start();
        $this->workers[] = $worker;

        return $worker;
    }

    private function awaitFile(string $name): void
    {
        $deadline = hrtime(true) + 4_000_000_000;
        $path = $this->directory.'/'.$name;
        do {
            clearstatcache(true, $path);
            if (is_file($path)) {
                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        $this->fail('Worker did not reach the expected test barrier.');
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

        return json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function admitFour(): void
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            (new AuthRateCounter)->admit($this->key);
        }
    }

    private function counterPath(): string
    {
        return $this->directory.'/state/'.$this->key.'.json';
    }

    private function state(): array
    {
        return json_decode(file_get_contents($this->counterPath()), true, flags: JSON_THROW_ON_ERROR);
    }
}
