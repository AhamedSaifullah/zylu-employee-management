<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use App\Services\SqliteWriteTransaction;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class SqliteWriteTransactionTest extends TestCase
{
    private const CONNECTION = 'batch_d_sqlite';

    private string $path;

    private string $rateDirectory;

    private PDO $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'zylu-writer-fixture-');
        $this->rateDirectory = sys_get_temp_dir().'/zylu-writer-rate-'.bin2hex(random_bytes(12));
        config([
            'auth_rate_limit.directory' => $this->rateDirectory,
            'database.connections.'.self::CONNECTION => [
                'driver' => 'sqlite',
                'database' => $this->path,
                'foreign_key_constraints' => true,
                'busy_timeout' => 40,
            ],
        ]);
        DB::setDefaultConnection(self::CONNECTION);
        $this->assertSame($this->path, DB::connection()->getDatabaseName());
        $this->assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertSame('delete', DB::scalar('PRAGMA journal_mode'));

        $this->other = new PDO('sqlite:'.$this->path);
        $this->other->exec('PRAGMA busy_timeout = 25');
        $this->other->exec('PRAGMA foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        if (isset($this->other)) {
            unset($this->other);
        }
        DB::purge(self::CONNECTION);
        if (isset($this->path)) {
            unlink($this->path);
        }
        if (isset($this->rateDirectory)) {
            File::deleteDirectory($this->rateDirectory);
        }

        parent::tearDown();
    }

    public function test_zero_row_update_reserves_the_writer_without_changing_accounts_or_triggering_updates(): void
    {
        Employee::factory()->create();
        $beforeUsers = DB::table('users')->get()->toJson();
        $beforeEmployees = DB::table('employees')->get()->toJson();
        DB::unprepared('CREATE TABLE fixture_audit (id INTEGER)');
        DB::unprepared('CREATE TRIGGER fixture_user_update AFTER UPDATE ON users
            BEGIN INSERT INTO fixture_audit VALUES (NEW.id); END');

        $result = (new SqliteWriteTransaction)->run(DB::connection(), function (Connection $connection): string {
            $this->assertSame(DB::connection(), $connection);
            $this->assertSame(250, $connection->scalar('PRAGMA busy_timeout'));

            try {
                $this->other->exec('UPDATE users SET id = id WHERE 0');
                $this->fail('Expected a competing writer to be blocked while the reservation is held.');
            } catch (PDOException $failure) {
                $this->assertSame(5, $failure->errorInfo[1]);
            }

            return 'reserved';
        });

        $this->assertSame('reserved', $result);
        $this->assertTrue($beforeUsers === DB::table('users')->get()->toJson(), 'User data changed.');
        $this->assertSame($beforeEmployees, DB::table('employees')->get()->toJson());
        $this->assertDatabaseCount('fixture_audit', 0);
        $this->assertCleanConnection();
    }

    public function test_existing_laravel_and_pdo_transactions_are_rejected_without_rollback(): void
    {
        $db = DB::connection();
        foreach ([true, false] as $laravel) {
            $laravel ? $db->beginTransaction() : $db->getPdo()->beginTransaction();
            try {
                (new SqliteWriteTransaction)->run($db, fn () => $this->fail('Unexpected callback.'));
                $this->fail('Expected existing transaction to be rejected.');
            } catch (LogicException) {
                $this->assertSame($laravel ? 1 : 0, $db->transactionLevel());
                $this->assertTrue($db->getPdo()->inTransaction());
                $this->assertSame(40, $db->scalar('PRAGMA busy_timeout'));
            } finally {
                $laravel ? $db->rollBack() : $db->getPdo()->rollBack();
            }
        }
    }

    public function test_busy_reservation_retries_after_rollback_and_commits_when_competing_writer_releases(): void
    {
        $this->blockWriter();
        $calls = 0;
        $helper = $this->helper(function (): void {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            $this->other->rollBack();
        });

        $result = $helper->run(DB::connection(), function () use (&$calls): string {
            $calls++;

            return 'committed';
        });

        $this->assertSame('committed', $result);
        $this->assertSame(1, $calls);
        $this->assertSame(1, $helper->pauses);
        $this->assertCleanConnection();
    }

    public function test_busy_exhaustion_has_three_total_attempts_and_restores_connection_state(): void
    {
        $this->blockWriter();
        $helper = $this->helper();
        $attempts = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$attempts): void {
            if ($sql === 'UPDATE users SET id = id WHERE 0') {
                $attempts++;
            }
        });
        try {
            $helper->run(DB::connection(), fn () => $this->fail('A blocked reservation ran the callback.'));
            $this->fail('Expected busy exhaustion.');
        } catch (QueryException $failure) {
            $this->assertSame('HY000', $failure->errorInfo[0]);
            $this->assertSame(5, $failure->errorInfo[1]);
            $this->assertSame(2, $helper->pauses);
            $this->assertSame(3, $attempts);
        } finally {
            $this->other->rollBack();
        }

        $this->assertCleanConnection();
        $this->assertSame('reused', $helper->run(DB::connection(), fn () => 'reused'));
    }

    public function test_non_busy_statement_failure_is_not_retried_and_leaves_a_clean_connection(): void
    {
        $helper = $this->helper();
        try {
            $helper->run(DB::connection(), fn (Connection $db) => $db->affectingStatement('UPDATE nonexistent_fixture SET id = 1'));
            $this->fail('Expected the invalid statement to fail.');
        } catch (QueryException $failure) {
            $this->assertSame(1, $failure->errorInfo[1]);
            $this->assertSame(0, $helper->pauses);
        }

        $this->assertCleanConnection();
    }

    public function test_a_non_busy_error_with_lock_wording_is_not_retried(): void
    {
        $helper = $this->helper();
        DB::unprepared('CREATE TABLE fixture_writes (id INTEGER)');
        DB::unprepared("CREATE TRIGGER fixture_reject_write BEFORE INSERT ON fixture_writes
            BEGIN SELECT RAISE(ABORT, 'database is locked'); END");

        try {
            $helper->run(DB::connection(), fn (Connection $db) => $db->insert('INSERT INTO fixture_writes VALUES (1)'));
            $this->fail('Expected the trigger to reject the statement.');
        } catch (QueryException $failure) {
            $this->assertSame(19, $failure->errorInfo[1]);
            $this->assertSame(0, $helper->pauses);
        }

        $this->assertCleanConnection();
    }

    public function test_busy_commit_can_retry_even_when_laravel_loses_track_of_the_open_pdo_transaction(): void
    {
        $pdo = DB::connection()->getPdo();
        $config = DB::connection()->getConfig();
        DB::purge(self::CONNECTION);
        DB::extend(self::CONNECTION, fn () => new class($pdo, $this->path, '', $config) extends SQLiteConnection
        {
            public function commit()
            {
                try {
                    parent::commit();
                } catch (PDOException $failure) {
                    // Reproduce the installed transaction() wrapper's counter divergence on commit failure.
                    $this->transactions = 0;

                    throw $failure;
                }
            }
        });

        $this->other->beginTransaction();
        $this->other->query('SELECT count(*) FROM users')->fetchColumn();
        $helper = $this->helper(function (): void {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            $this->assertDatabaseCount('users', 0);
            $this->other->rollBack();
        });
        $attempts = 0;

        $result = $helper->run(DB::connection(), function () use (&$attempts): int {
            User::factory()->create();
            $attempts++;

            return $attempts;
        });

        $this->assertSame(2, $result);
        $this->assertSame(1, $helper->pauses);
        $this->assertDatabaseCount('users', 1);
        $this->assertCleanConnection();
    }

    public function test_failed_login_commits_return_no_token_and_the_same_connection_can_be_reused(): void
    {
        config([
            'logging.default' => 'null',
            'auth_rate_limit.directory' => $this->rateDirectory,
        ]);
        $user = Employee::factory()->create()->user;
        $this->other->beginTransaction();
        $this->other->query('SELECT count(*) FROM personal_access_tokens')->fetchColumn();
        $helper = $this->helper();
        $this->app->instance(SqliteWriteTransaction::class, $helper);
        $payload = ['email' => $user->email, 'password' => 'password'];

        try {
            $this->postJson('/api/v1/auth/login', $payload)
                ->assertInternalServerError()->assertExactJson(['message' => 'An unexpected error occurred.']);
            $this->assertSame(2, $helper->pauses);
        } finally {
            $this->other->rollBack();
        }

        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertCleanConnection();
        $this->postJson('/api/v1/auth/login', $payload)->assertOk()->assertJsonStructure(['data' => ['access_token']]);
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_rollback_failure_discards_the_connection_without_retrying(): void
    {
        $pdo = DB::connection()->getPdo();
        $config = DB::connection()->getConfig();
        DB::purge(self::CONNECTION);
        DB::extend(self::CONNECTION, fn () => new class($pdo, $this->path, '', $config) extends SQLiteConnection
        {
            public function rollBack($toLevel = null)
            {
                throw new RuntimeException('Simulated rollback failure.');
            }
        });

        $helper = $this->helper();
        try {
            $helper->run(DB::connection(), fn () => throw new RuntimeException('Fixture domain failure.'));
            $this->fail('Expected cleanup failure.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Could not clean up the SQLite writer transaction.', $failure->getMessage());
            $this->assertArrayNotHasKey(self::CONNECTION, DB::getConnections());
            $this->assertSame(0, $helper->pauses);
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function test_busy_error_without_an_open_transaction_at_commit_is_not_retried(): void
    {
        $pdo = DB::connection()->getPdo();
        $config = DB::connection()->getConfig();
        DB::purge(self::CONNECTION);
        DB::extend(self::CONNECTION, fn () => new class($pdo, $this->path, '', $config) extends SQLiteConnection
        {
            public function commit()
            {
                parent::commit();

                $failure = new PDOException('Fixture ambiguous commit.');
                $failure->errorInfo = ['HY000', 5, 'Fixture ambiguous commit.'];

                throw $failure;
            }
        });

        $helper = $this->helper();
        try {
            $helper->run(DB::connection(), fn () => 'must not escape');
            $this->fail('Expected an ambiguous commit to fail.');
        } catch (PDOException $failure) {
            $this->assertSame(5, $failure->errorInfo[1]);
            $this->assertSame(0, $helper->pauses);
        }

        $this->assertCleanConnection();
    }

    public function test_timeout_restoration_failure_preserves_the_committed_result_and_discards_the_connection(): void
    {
        $connection = $this->connectionWithFailedTimeoutRestoration();
        $helper = $this->helper();
        $calls = 0;

        $result = $helper->run($connection, function () use (&$calls): int {
            $calls++;

            return User::factory()->create()->id;
        });

        $this->assertSame(1, $calls);
        $this->assertSame(0, $helper->pauses);
        $this->assertArrayNotHasKey(self::CONNECTION, DB::getConnections());
        $this->assertNull($connection->getRawPdo());
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', ['id' => $result]);
        $this->assertCleanConnection();
    }

    public function test_timeout_restoration_failure_preserves_the_original_failure_and_discards_the_connection(): void
    {
        $connection = $this->connectionWithFailedTimeoutRestoration();
        $helper = $this->helper();
        $original = new RuntimeException('Original operation failure.');
        $calls = 0;

        try {
            $helper->run($connection, function () use ($original, &$calls): never {
                $calls++;
                User::factory()->create();

                throw $original;
            });
            $this->fail('Expected the original failure.');
        } catch (RuntimeException $failure) {
            $this->assertSame($original, $failure);
        }

        $this->assertSame(1, $calls);
        $this->assertSame(0, $helper->pauses);
        $this->assertArrayNotHasKey(self::CONNECTION, DB::getConnections());
        $this->assertNull($connection->getRawPdo());
        $this->assertDatabaseCount('users', 0);
        $this->assertCleanConnection();
        $this->assertSame('usable', $helper->run(DB::connection(), fn () => 'usable'));
    }

    public function test_login_keeps_one_usable_committed_token_if_timeout_restoration_fails(): void
    {
        $user = Employee::factory()->create()->user;
        $connection = $this->connectionWithFailedTimeoutRestoration();
        $helper = $this->helper();
        $this->app->instance(SqliteWriteTransaction::class, $helper);

        $login = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->assertSame(0, $helper->pauses);
        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($connection, DB::connection());
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->withToken($login->json('data.access_token'))->get('/api/v1/auth/me')->assertOk();
        $this->assertCleanConnection();
    }

    private function connectionWithFailedTimeoutRestoration(): SQLiteConnection
    {
        $config = DB::connection()->getConfig();
        DB::purge(self::CONNECTION);
        $pdo = new class('sqlite:'.$this->path) extends PDO
        {
            public function exec(string $statement): int|false
            {
                if ($statement === 'PRAGMA busy_timeout = 40') {
                    throw new RuntimeException('Fixture timeout restoration failure.');
                }

                return parent::exec($statement);
            }
        };
        $pdo->prepare('PRAGMA busy_timeout = 40')->execute();
        $pdo->exec('PRAGMA foreign_keys = ON');
        DB::extend(self::CONNECTION, function () use ($pdo, $config): SQLiteConnection {
            DB::forgetExtension(self::CONNECTION);

            return new SQLiteConnection($pdo, $this->path, '', $config);
        });

        return DB::connection();
    }

    private function helper(?Closure $onRetry = null): SqliteWriteTransaction
    {
        return new class($onRetry) extends SqliteWriteTransaction
        {
            public int $pauses = 0;

            public function __construct(private readonly ?Closure $onRetry) {}

            protected function pauseBeforeRetry(): void
            {
                $this->pauses++;
                if ($this->onRetry !== null) {
                    ($this->onRetry)();
                }
            }
        };
    }

    private function blockWriter(): void
    {
        $this->other->beginTransaction();
        $this->other->exec('UPDATE users SET id = id WHERE 0');
    }

    private function assertCleanConnection(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertSame(40, DB::scalar('PRAGMA busy_timeout'));
    }
}
