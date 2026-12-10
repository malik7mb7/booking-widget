<?php

declare(strict_types=1);

namespace BookingWidget;

/** Turns opening hours into bookable times, in the business time zone. Pure: no network, no files. */
final class Schedule
{
    private \DateTimeZone $zone;

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config, private readonly int $now)
    {
        $this->zone = new \DateTimeZone($config['timezone']);
    }

    public function today(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $this->now))->setTimezone($this->zone)->setTime(0, 0);
    }

    /**
     * Times that opening hours, notice and horizon allow on one date. Calendar events are not considered here.
     *
     * @return list<array{start: \DateTimeImmutable, end: \DateTimeImmutable}>
     */
    public function slots(string $date, int $minutes): array
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->zone);
        if ($day === false || $day->format('Y-m-d') !== $date || in_array($date, $this->config['closed_dates'], true)) {
            return [];
        }
        $today = $this->today();
        $last = $today->modify('+' . $this->config['max_days_ahead'] . ' days');
        if ($date < $today->format('Y-m-d') || $date > $last->format('Y-m-d')) {
            return [];
        }
        $earliest = $this->now + $this->config['min_notice_minutes'] * 60;
        $slots = [];
        foreach ($this->config['hours'][Config::DAYS[(int) $day->format('w')]] ?? [] as [$from, $to]) {
            $close = new \DateTimeImmutable("$date $to", $this->zone);
            for ($m = self::toMinutes($from); $m < self::toMinutes($to); $m += $this->config['slot_step_minutes']) {
                $wall = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
                $start = new \DateTimeImmutable("$date $wall", $this->zone);
                // A wall time skipped by daylight saving does not exist: PHP moves it forward, so it no longer matches.
                if ($start->format('H:i') !== $wall || $start->getTimestamp() < $earliest) {
                    continue;
                }
                $end = (new \DateTimeImmutable('@' . ($start->getTimestamp() + $minutes * 60)))->setTimezone($this->zone);
                if ($end <= $close) {
                    $slots[] = ['start' => $start, 'end' => $end];
                }
            }
        }
        return $slots;
    }

    /** @return list<string> dates that have at least one possible time */
    public function openDates(int $minutes): array
    {
        $dates = [];
        for ($i = 0; $i <= $this->config['max_days_ahead']; $i++) {
            $date = $this->today()->modify("+$i days")->format('Y-m-d');
            if ($this->slots($date, $minutes) !== []) {
                $dates[] = $date;
            }
        }
        return $dates;
    }

    /**
     * True when [start - buffer, end + buffer) touches no busy period.
     *
     * @param list<array{0: int, 1: int}> $busy timestamps
     */
    public static function isFree(int $start, int $end, array $busy, int $bufferSeconds): bool
    {
        foreach ($busy as [$from, $to]) {
            if ($start - $bufferSeconds < $to && $end + $bufferSeconds > $from) {
                return false;
            }
        }
        return true;
    }

    private static function toMinutes(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
