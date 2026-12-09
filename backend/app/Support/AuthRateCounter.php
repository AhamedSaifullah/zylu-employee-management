<?php

namespace App\Support;

use Illuminate\Support\Facades\Date;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class AuthRateCounter
{
    private const MAX_ATTEMPTS = 5;

    private const WINDOW_SECONDS = 60;

    private const ACQUISITION_NANOSECONDS = 1_000_000_000;

    public function admit(string $key): void
    {
        if (! preg_match('/\A[0-9a-f]{64}\z/', $key)) {
            throw new RuntimeException('Invalid rate admission key.');
        }

        $directory = $this->storageDirectory();
        $lockPath = $directory.'/'.$key.'.lock';
        $counterPath = $directory.'/'.$key.'.json';
        clearstatcache(true, $lockPath);
        if (is_link($lockPath) || (file_exists($lockPath) && ! is_file($lockPath))) {
            throw new RuntimeException('Rate admission lock is invalid.');
        }
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Could not open the rate admission lock.');
        }

        try {
            if (! @chmod($lockPath, 0600)) {
                throw new RuntimeException('Could not secure the rate admission lock.');
            }
            $this->acquire($lock);

            $state = $this->readCounter($counterPath);
            $isNew = $state === null;
            $now = Date::now('UTC')->getTimestamp();

            if ($state !== null && $state['expires_at'] > $now + self::WINDOW_SECONDS) {
                throw new RuntimeException('Rate admission counter expiry is invalid.');
            }

            if ($state === null || $state['expires_at'] <= $now) {
                $state = ['expires_at' => $now + self::WINDOW_SECONDS, 'attempts' => 0];
            } elseif ($state['attempts'] === self::MAX_ATTEMPTS) {
                throw new TooManyRequestsHttpException($state['expires_at'] - $now, 'Too many attempts.');
            }

            $state['attempts']++;
            $this->persistCounter($directory, $counterPath, $state, $isNew);
        } finally {
            // Closing the owning handle releases the advisory lock.
            fclose($lock);
        }
    }

    private function storageDirectory(): string
    {
        $directory = config('auth_rate_limit.directory');
        if (! is_string($directory) || $directory === '') {
            throw new RuntimeException('Rate admission storage is not configured.');
        }

        clearstatcache(true, $directory);
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not initialize rate admission storage.');
        }

        $mode = @fileperms($directory);
        if (is_link($directory) || $mode === false || ($mode & 0077) !== 0
            || ! is_readable($directory) || ! is_writable($directory) || ! is_executable($directory)) {
            throw new RuntimeException('Rate admission storage is unavailable or insecure.');
        }

        return $directory;
    }

    /** @param resource $lock */
    private function acquire($lock): void
    {
        $deadline = hrtime(true) + self::ACQUISITION_NANOSECONDS;

        do {
            if (@flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return;
            }
            if ($wouldBlock !== 1) {
                throw new RuntimeException('Could not acquire the rate admission lock.');
            }

            $remaining = $deadline - hrtime(true);
            if ($remaining > 0) {
                usleep((int) min(10_000, intdiv($remaining + 999, 1000)));
            }
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Rate admission lock timed out.');
    }

    /** @return array{expires_at: int, attempts: int}|null */
    private function readCounter(string $path): ?array
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Rate admission counter is invalid.');
        }
        if (! file_exists($path)) {
            return null;
        }

        $contents = is_file($path) ? @file_get_contents($path, length: 257) : false;
        if ($contents === false || strlen($contents) > 256) {
            throw new RuntimeException('Could not read the rate admission counter.');
        }

        try {
            $state = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Rate admission counter is invalid.');
        }

        if (! is_array($state) || count($state) !== 2
            || ! is_int($state['expires_at'] ?? null) || $state['expires_at'] <= 0
            || ! is_int($state['attempts'] ?? null) || $state['attempts'] < 1
            || $state['attempts'] > self::MAX_ATTEMPTS) {
            throw new RuntimeException('Rate admission counter is invalid.');
        }

        return $state;
    }

    /** @param array{expires_at: int, attempts: int} $state */
    private function persistCounter(string $directory, string $path, array $state, bool $isNew): void
    {
        $contents = json_encode($state, JSON_THROW_ON_ERROR);
        $temporary = @tempnam($directory, 'counter-');
        if ($temporary === false) {
            throw new RuntimeException('Could not prepare the rate admission counter.');
        }

        try {
            if (dirname($temporary) !== realpath($directory)) {
                throw new RuntimeException('Rate admission counter was prepared outside its storage directory.');
            }

            $stream = @fopen($temporary, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Could not open the temporary rate admission counter.');
            }

            try {
                if (@fwrite($stream, $contents) !== strlen($contents) || ! @fflush($stream)) {
                    throw new RuntimeException('Could not persist the rate admission counter.');
                }
            } finally {
                $closed = @fclose($stream);
            }

            // A first publication must fail if a counter exists but could not be observed.
            if (! $closed || ! ($isNew ? @link($temporary, $path) : @rename($temporary, $path))) {
                throw new RuntimeException('Could not replace the rate admission counter.');
            }
            if (! $isNew) {
                $temporary = null;
            }
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }
}
