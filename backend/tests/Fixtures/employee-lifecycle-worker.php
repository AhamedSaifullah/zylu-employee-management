<?php

use App\Http\Controllers\Api\V1\EmployeeController;
use App\Services\SqliteWriteTransaction;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$directory = $input['directory'];
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
config([
    'database.connections.lifecycle_worker' => [
        'driver' => 'sqlite', 'database' => $directory.'/database.sqlite', 'foreign_key_constraints' => true,
    ],
    'logging.default' => 'null',
    'app.debug' => false,
    'auth_rate_limit.directory' => $directory.'/rate',
]);
DB::setDefaultConnection('lifecycle_worker');

$awaitRelease = static function () use ($directory): void {
    $deadline = microtime(true) + 8;
    while (! is_file($directory.'/release')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Release signal timed out.');
        }
        usleep(1000);
    }
};

if ($input['pause_after_authorization'] ?? false) {
    $app->instance(EmployeeController::class, new class($directory, $awaitRelease) extends EmployeeController
    {
        public function __construct(private readonly string $directory, private readonly Closure $awaitRelease) {}

        public function index(Request $request): JsonResponse
        {
            touch($this->directory.'/authorized');
            ($this->awaitRelease)();

            return parent::index($request);
        }
    });
} elseif ($input['first']) {
    DB::listen(static function (QueryExecuted $query) use ($directory, $awaitRelease): void {
        if ($query->sql === 'UPDATE users SET id = id WHERE 0') {
            touch($directory.'/reserved');
            $awaitRelease();
        }
    });
} else {
    $app->instance(SqliteWriteTransaction::class, new class($directory) extends SqliteWriteTransaction
    {
        public function __construct(private readonly string $directory) {}

        protected function pauseBeforeRetry(): void
        {
            touch($this->directory.'/contended');
            $deadline = microtime(true) + 8;
            while (! is_file($this->directory.'/committed')) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('Writer commit signal timed out.');
                }
                usleep(1000);
            }
            parent::pauseBeforeRetry();
        }
    });
}

$request = Request::create(
    $input['path'],
    $input['method'],
    server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => $input['authorization']],
    content: json_encode($input['body'], JSON_THROW_ON_ERROR),
);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
$connection = DB::connection();
$result = [
    'status' => $response->getStatusCode(),
    'idle' => $connection->transactionLevel() === 0 && ! $connection->getPdo()->inTransaction(),
];
if ($input['path'] === '/api/v1/auth/login' && $result['status'] === 200) {
    $result['bearer'] = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['access_token'];
}
umask(0077);
file_put_contents($directory.($input['first'] ? '/first.json' : '/second.json'), json_encode($result, JSON_THROW_ON_ERROR));
if ($input['first']) {
    touch($directory.'/committed');
}
