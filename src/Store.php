<?php

declare(strict_types=1);

namespace BookingWidget;

/** The few files kept on the server: the booking lock, rate counters, a secret salt and the access token. */
final class Store
{
    private const MAX_COUNTERS = 20000;
    /** Limits shared by all visitors. They live in their own file, so a flood of visitors cannot push them out. */
    private const GLOBAL_KEYS = ['all', 'bookings'];

    public function __construct(private readonly string $dir)
    {
    }

    /**
     * Run $work while holding the one booking lock, so two requests cannot both see a time as free.
     * Works between processes on one server with a local disk.
     */
    public function withBookingLock(callable $work, float $waitSeconds = 15.0): mixed
    {
        $handle = $this->open('booking.lock');
        try {
            $deadline = microtime(true) + $waitSeconds;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new ApiError(503, 'busy');
                }
                usleep(50000);
            }
            return $work();
        } finally {
            fclose($handle);
        }
    }

    /** Count one use of $key and return false when it is already at $max within the window. */
    public function allow(string $key, int $max, int $windowSeconds, int $now): bool
    {
        return $this->counters($key, static function (array &$all) use ($key, $max, $windowSeconds, $now): bool {
            $entry = $all[$key] ?? [0, $now + $windowSeconds];
            if ($entry[0] >= $max) {
                return false;
            }
            $entry[0]++;
            $all[$key] = $entry;
            return true;
        }, $now);
    }

    public function count(string $key, int $now): int
    {
        return $this->counters($key, static fn (array &$all): int => $all[$key][0] ?? 0, $now);
    }

    /** A keyed hash, so that stored values cannot be turned back into IP addresses or phone numbers by guessing. */
    public function hash(string $value): string
    {
        $handle = $this->open('salt');
        try {
            flock($handle, LOCK_EX);
            $salt = (string) stream_get_contents($handle);
            if (strlen($salt) !== 64) {
                $salt = bin2hex(random_bytes(32));
                ftruncate($handle, 0);
                rewind($handle);
                if (fwrite($handle, $salt) !== 64) {
                    throw new \RuntimeException('Cannot write to data_dir.');
                }
            }
        } finally {
            fclose($handle);
        }
        return hash_hmac('sha256', $value, $salt);
    }

    public function readToken(string $key, int $now): ?string
    {
        $handle = $this->open('token.json');
        try {
            flock($handle, LOCK_SH);
            $data = json_decode((string) stream_get_contents($handle), true);
        } finally {
            fclose($handle);
        }
        if (($data['key'] ?? null) === $key && ($data['expires'] ?? 0) > $now + 60) {
            return $data['token'];
        }
        return null;
    }

    public function writeToken(string $key, string $token, int $expires): void
    {
        $handle = $this->open('token.json');
        try {
            flock($handle, LOCK_EX);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode(['key' => $key, 'token' => $token, 'expires' => $expires], JSON_THROW_ON_ERROR));
        } finally {
            fclose($handle);
        }
    }

    public function forgetToken(): void
    {
        $handle = $this->open('token.json');
        try {
            flock($handle, LOCK_EX);
            ftruncate($handle, 0);
        } finally {
            fclose($handle);
        }
    }

    /** @return resource */
    private function open(string $name)
    {
        $file = $this->dir . '/' . $name;
        $new = !is_file($file);
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('Cannot write to data_dir.');
        }
        if ($new) {
            @chmod($file, 0600);
        }
        return $handle;
    }

    private function counters(string $key, callable $change, int $now): mixed
    {
        $shared = in_array($key, self::GLOBAL_KEYS, true);
        $handle = $this->open($shared ? 'global.json' : 'counters.json');
        try {
            flock($handle, LOCK_EX);
            $all = json_decode((string) stream_get_contents($handle), true);
            $all = array_filter(is_array($all) ? $all : [], static fn ($e): bool => $e[1] > $now);
            $result = $change($all);
            if (!$shared && count($all) > self::MAX_COUNTERS) {
                $all = array_slice($all, -self::MAX_COUNTERS, null, true);
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode((object) $all, JSON_THROW_ON_ERROR));
            return $result;
        } finally {
            fclose($handle);
        }
    }
}
