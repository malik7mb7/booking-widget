<?php

declare(strict_types=1);

namespace BookingWidget;

/**
 * The few files kept on the server: the booking lock, rate counters, a secret salt, the access token and the
 * times of bookings made in the last few minutes. No names, numbers or notes.
 *
 * Each file is replaced whole (written to a temporary file, then renamed) while a separate lock file is held,
 * so a full disk or a stopped process leaves the old content in place instead of an empty or cut file.
 */
final class Store
{
    private const MAX_COUNTERS = 20000;
    /** Limits shared by all visitors. They live in their own file, so a flood of visitors cannot push them out. */
    private const GLOBAL_KEYS = ['all', 'bookings'];
    /** How long a new booking blocks its time here, in case Google's free/busy answer does not show it yet. */
    public const RECENT_SECONDS = 600;

    private ?string $salt = null;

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
        return $this->counters($key, static fn (array &$all): int => $all[$key][0] ?? 0, $now, false);
    }

    /** Remember a booked period and its event id for a few minutes. Call it while holding the booking lock. */
    public function rememberBooking(int $start, int $end, string $eventId, int $now): void
    {
        $this->update('recent.json', true, static function (mixed $data) use ($start, $end, $eventId, $now): array {
            $kept = self::liveRecent($data, $now);
            $kept[] = [$start, $end, $now + self::RECENT_SECONDS, $eventId];
            return [null, json_encode($kept, JSON_THROW_ON_ERROR)];
        });
    }

    /** @return list<array{0: int, 1: int, 2: string}> start, end and event id of bookings made here in the last few minutes */
    public function recentBookings(int $now): array
    {
        return $this->update('recent.json', false, static fn (mixed $data): array => [
            array_map(static fn (array $e): array => [$e[0], $e[1], $e[3]], self::liveRecent($data, $now)),
            null,
        ]);
    }

    /** A keyed hash, so that stored values cannot be turned back into IP addresses or phone numbers by guessing. */
    public function hash(string $value): string
    {
        $this->salt ??= $this->update('salt', true, static function (mixed $data, string $raw): array {
            if (preg_match('/^[0-9a-f]{64}$/D', $raw)) {
                return [$raw, null];
            }
            $salt = bin2hex(random_bytes(32));
            return [$salt, $salt];
        }, false);
        return hash_hmac('sha256', $value, $this->salt);
    }

    public function readToken(string $key, int $now): ?string
    {
        return $this->update('token.json', false, static function (mixed $data) use ($key, $now): array {
            $valid = is_array($data) && ($data['key'] ?? null) === $key && is_string($data['token'] ?? null)
                && is_int($data['expires'] ?? null) && $data['expires'] > $now + 60;
            return [$valid ? $data['token'] : null, null];
        });
    }

    public function writeToken(string $key, string $token, int $expires): void
    {
        $content = json_encode(['key' => $key, 'token' => $token, 'expires' => $expires], JSON_THROW_ON_ERROR);
        $this->update('token.json', true, static fn (): array => [null, $content]);
    }

    public function forgetToken(): void
    {
        $this->update('token.json', true, static fn (): array => [null, '{}']);
    }

    /**
     * @param mixed $data decoded recent.json
     * @return list<array{0: int, 1: int, 2: int, 3: string}>
     */
    private static function liveRecent(mixed $data, int $now): array
    {
        $kept = [];
        foreach (is_array($data) ? $data : [] as $e) {
            if (is_array($e) && array_is_list($e) && count($e) === 4 && is_int($e[0]) && is_int($e[1]) && is_int($e[2])
                && is_string($e[3]) && $e[2] > $now && $e[1] > $now) {
                $kept[] = $e;
            }
        }
        return $kept;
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

    /**
     * Read a file under its lock and, when $work returns new content, replace the file.
     *
     * @param callable(mixed $data, string $raw): array{0: mixed, 1: string|null} $work
     */
    private function update(string $name, bool $write, callable $work, bool $json = true): mixed
    {
        $lock = $this->open($name . '.lock');
        try {
            flock($lock, $write ? LOCK_EX : LOCK_SH);
            $file = $this->dir . '/' . $name;
            $raw = is_file($file) ? (string) @file_get_contents($file) : '';
            $data = null;
            if ($json && $raw !== '') {
                $data = json_decode($raw, true);
                if ($data === null) {
                    error_log("booking-widget: data_dir/$name could not be read and starts again empty.");
                }
            }
            [$result, $content] = $work($data, $raw);
            if ($write && $content !== null) {
                $this->replace($file, $content);
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private function replace(string $file, string $content): void
    {
        $temp = $file . '.tmp';
        $written = @file_put_contents($temp, $content);
        if ($written === strlen($content)) {
            @chmod($temp, 0600);
            if (@rename($temp, $file)) {
                return;
            }
        }
        @unlink($temp);
        // Failing is safer than going on: an empty counter file would lift every limit.
        throw new \RuntimeException('Cannot write ' . basename($file) . ' in data_dir. Is the disk or quota full?');
    }

    private function counters(string $key, callable $change, int $now, bool $write = true): mixed
    {
        $shared = in_array($key, self::GLOBAL_KEYS, true);
        return $this->update($shared ? 'global.json' : 'counters.json', $write, static function (mixed $data) use ($change, $now, $shared): array {
            $all = array_filter(is_array($data) ? $data : [], static fn ($e): bool => is_array($e) && is_int($e[0] ?? null) && is_int($e[1] ?? null) && $e[1] > $now);
            $result = $change($all);
            if (!$shared && count($all) > self::MAX_COUNTERS) {
                $all = array_slice($all, -self::MAX_COUNTERS, null, true);
            }
            return [$result, json_encode((object) $all, JSON_THROW_ON_ERROR)];
        });
    }
}
