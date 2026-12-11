<?php

declare(strict_types=1);

namespace BookingWidget;

/** The three actions of the API: config, slots and book. */
final class App
{
    private Schedule $schedule;
    private Store $store;
    private Google $google;

    /** @param array<string, mixed> $config already validated */
    public function __construct(private readonly array $config, private readonly int $now)
    {
        $this->schedule = new Schedule($config, $now);
        $this->store = new Store($config['data_dir']);
        $this->google = new Google($config['google'], $this->store);
    }

    /** @return array<string, mixed> what the widget needs to draw itself; nothing private */
    public function publicConfig(string $ip): array
    {
        $this->limit('config', $ip, $this->config['limits']['slot_requests_per_ip_per_10_minutes'], 600);
        $services = [];
        foreach ($this->config['services'] as $s) {
            $services[] = ['id' => $s['id'], 'name' => $s['name'], 'minutes' => $s['minutes']];
        }
        return [
            'business' => $this->config['business']['name'],
            'timezone' => $this->config['timezone'],
            'services' => $services,
            'dates' => $this->schedule->openDates(min(array_column($services, 'minutes'))),
            'privacyUrl' => $this->config['privacy_url'],
            'arabicMonths' => $this->config['arabic_months'],
        ];
    }

    /** @return array<string, mixed> */
    public function slots(string $serviceId, string $date, string $ip): array
    {
        $this->limit('slots', $ip, $this->config['limits']['slot_requests_per_ip_per_10_minutes'], 600);
        $service = Input::service($serviceId, $this->config);
        if (!preg_match('/^\d{4}-\d\d-\d\d$/D', $date)) {
            throw new ApiError(400, 'invalid_input', 'date');
        }
        $candidates = $this->schedule->slots($date, $service['minutes']);
        $free = [];
        if ($candidates !== []) {
            $buffer = $this->config['buffer_minutes'] * 60;
            $busy = $this->busy(
                $candidates[0]['start']->getTimestamp() - $buffer,
                max(array_map(static fn (array $s): int => $s['end']->getTimestamp(), $candidates)) + $buffer,
            );
            foreach ($candidates as $slot) {
                if (Schedule::isFree($slot['start']->getTimestamp(), $slot['end']->getTimestamp(), $busy, $buffer)) {
                    $free[] = ['start' => $slot['start']->format('c'), 'time' => $slot['start']->format('H:i')];
                }
            }
        }
        return ['date' => $date, 'slots' => $free];
    }

    /**
     * @param array<mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    public function book(array $body, string $ip): array
    {
        $limits = $this->config['limits'];
        $this->limit('book', $ip, $limits['booking_attempts_per_ip_per_hour'], 3600);
        $booking = Input::booking($body, $this->config);

        // The same request sent twice gives the same id, so it cannot create two events.
        $eventId = hash('sha256', implode('|', [$booking['requestId'], $booking['service']['id'], $booking['start'], $booking['phone']]));

        return $this->store->withBookingLock(function () use ($booking, $eventId, $limits): array {
            $answer = fn (\DateTimeImmutable $start): array => [
                'ok' => true,
                'start' => $booking['start'],
                'whatsappUrl' => Messages::confirmationLink($this->config, $booking, $start),
            ];
            $details = $this->store->hash('details|' . $booking['name'] . "\n" . $booking['note']);

            // A retry comes first: the time may no longer be offered although this visitor did book it.
            $existing = $this->google->getEvent($eventId);
            if ($existing !== null) {
                if (($existing['status'] ?? '') === 'cancelled') {
                    throw new ApiError(409, 'slot_taken');
                }
                // Changed name or note is not silently dropped: say that the earlier booking stands.
                if (($existing['extendedProperties']['private']['bookingDetails'] ?? $details) !== $details) {
                    throw new ApiError(409, 'already_booked');
                }
                // This id was only ever stored with this exact start text, so it parses.
                return ['status' => 200, 'body' => $answer(new \DateTimeImmutable($booking['start']))];
            }

            // Only a time that the schedule itself offers can be booked, written exactly as the server wrote it.
            $slot = null;
            foreach ($this->schedule->slots(substr($booking['start'], 0, 10), $booking['service']['minutes']) as $candidate) {
                if ($candidate['start']->format('c') === $booking['start']) {
                    $slot = $candidate;
                    break;
                }
            }
            if ($slot === null) {
                throw new ApiError(409, 'slot_taken');
            }
            if ($this->store->count('bookings', $this->now) >= $limits['bookings_per_day']) {
                throw new ApiError(429, 'daily_limit');
            }
            $phoneHash = $this->store->hash('phone|' . $booking['phone']);
            if ($this->google->upcomingFor($phoneHash, $this->now) >= $limits['upcoming_bookings_per_phone']) {
                throw new ApiError(429, 'too_many_bookings');
            }
            $start = $slot['start']->getTimestamp();
            $end = $slot['end']->getTimestamp();
            $buffer = $this->config['buffer_minutes'] * 60;
            if (!Schedule::isFree($start, $end, $this->busy($start - $buffer, $end + $buffer), $buffer)) {
                throw new ApiError(409, 'slot_taken');
            }
            $event = ['id' => $eventId] + Messages::event($this->config, $booking, $slot['start']) + [
                'start' => ['dateTime' => $slot['start']->format('c'), 'timeZone' => $this->config['timezone']],
                'end' => ['dateTime' => $slot['end']->format('c'), 'timeZone' => $this->config['timezone']],
                'extendedProperties' => ['private' => ['bookingPhone' => $phoneHash, 'bookingDetails' => $details]],
            ];
            try {
                $this->google->insertEvent($event);
            } catch (GoogleError $e) {
                // The answer can be lost after Google saved the event, so look before reporting a failure.
                $saved = $this->google->getEvent($eventId);
                if ($saved === null || ($saved['status'] ?? '') === 'cancelled') {
                    throw $e;
                }
            }
            $this->store->rememberBooking($start, $end, $eventId, $this->now);
            $this->store->allow('bookings', $limits['bookings_per_day'], 86400, $this->now);
            return ['status' => 201, 'body' => $answer($slot['start'])];
        });
    }

    /**
     * Busy periods from Google plus the bookings made here in the last few minutes. Google does not promise that
     * free/busy shows a new event as soon as it is saved, and the lock only helps if the next check sees it.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function busy(int $from, int $to): array
    {
        $busy = $this->google->busy($from, $to);
        foreach ($this->store->recentBookings($this->now) as [$start, $end, $eventId]) {
            if ($start >= $to || $end <= $from) {
                continue;
            }
            // An event the owner has already deleted frees its time. One Google cannot find yet still blocks it.
            $event = $this->google->getEvent($eventId);
            if (($event['status'] ?? '') !== 'cancelled') {
                $busy[] = [$start, $end];
            }
        }
        return $busy;
    }

    private function limit(string $action, string $ip, int $max, int $window): void
    {
        $everyone = $this->config['limits']['requests_per_minute'];
        // When the shared limit is already full, stop here and remember nothing about this visitor.
        if ($this->store->count('all', $this->now) >= $everyone) {
            throw new ApiError(429, 'rate_limited');
        }
        $key = "$action:" . substr($this->store->hash('ip|' . self::visitor($ip)), 0, 24);
        // The per-visitor limit comes first, so one blocked visitor cannot use up the limit for everyone.
        if (!$this->store->allow($key, $max, $window, $this->now) || !$this->store->allow('all', $everyone, 60, $this->now)) {
            throw new ApiError(429, 'rate_limited');
        }
    }

    /** What counts as one visitor: an IPv4 address, or an IPv6 /64, which one customer usually holds whole. */
    private static function visitor(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }
        // ::ffff:a.b.c.d is an IPv4 visitor seen on an IPv6 socket. All of them share the first 64 bits.
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }
        return bin2hex(substr($packed, 0, 8));
    }
}
