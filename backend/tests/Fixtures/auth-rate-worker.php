<?php

use App\Support\AuthRateCounter;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

require __DIR__.'/../../vendor/autoload.php';

[, $directory, $key, $worker, $mode] = $argv;

$app = new Container;
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Repository(['auth_rate_limit' => ['directory' => $directory.'/state']]));
$app->instance('date', new DateFactory);

$wait = function (string $barrier) use ($directory): void {
    $deadline = hrtime(true) + 10_000_000_000;
    do {
        clearstatcache(true, $directory.'/'.$barrier);
        if (is_file($directory.'/'.$barrier)) {
            return;
        }
        usleep(10_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException('Test barrier deadline exceeded.');
};

if ($mode === 'concurrent') {
    touch($directory.'/'.$worker.'.ready');
    $wait('start');
} elseif ($mode === 'stall') {
    Date::useCallable(function ($date) use ($directory, $worker, $wait) {
        touch($directory.'/'.$worker.'.locked');
        $wait($worker.'.resume');

        return $date;
    });
} elseif ($mode === 'short-write') {
    pcntl_signal(SIGXFSZ, SIG_IGN);
    if (! posix_setrlimit(POSIX_RLIMIT_FSIZE, 12, 12)) {
        throw new RuntimeException('Could not enforce the test file size limit.');
    }
}

$started = hrtime(true);
try {
    (new AuthRateCounter)->admit($key);
    if ($mode === 'post-commit') {
        touch($directory.'/'.$worker.'.persisted');
        $wait($worker.'.resume');
    }
    $result = ['status' => 204];
} catch (TooManyRequestsHttpException $exception) {
    $result = ['status' => 429, 'retry_after' => (int) $exception->getHeaders()['Retry-After']];
} catch (RuntimeException $exception) {
    $result = ['status' => 500, 'error' => $exception->getMessage()];
}

$result['elapsed_ms'] = (int) ((hrtime(true) - $started) / 1_000_000);
echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
