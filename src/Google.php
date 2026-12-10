<?php

declare(strict_types=1);

namespace BookingWidget;

/** The Google Calendar calls this project needs, signed in as a service account. */
final class Google
{
    private const SCOPES = 'https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy';

    /** @param array<string, string> $settings the "google" part of the config */
    public function __construct(private readonly array $settings, private readonly Store $store)
    {
    }

    /** @return list<array{0: int, 1: int}> busy periods as timestamps */
    public function busy(int $from, int $to): array
    {
        $id = $this->settings['calendar_id'];
        [$status, $body] = $this->api('POST', '/calendar/v3/freeBusy', [
            'timeMin' => gmdate('Y-m-d\TH:i:s\Z', $from),
            'timeMax' => gmdate('Y-m-d\TH:i:s\Z', $to),
            'items' => [['id' => $id]],
        ]);
        $calendar = $body['calendars'][$id] ?? null;
        // A calendar that is not shared comes back with errors and no busy times. That is not "free".
        if ($status !== 200 || !is_array($calendar) || !empty($calendar['errors']) || !is_array($calendar['busy'] ?? null)) {
            $reason = $calendar['errors'][0]['reason'] ?? $body['error']['errors'][0]['reason'] ?? 'unexpected answer';
            throw new GoogleError("freeBusy failed: HTTP $status, $reason");
        }
        $busy = [];
        foreach ($calendar['busy'] as $period) {
            $start = strtotime((string) ($period['start'] ?? ''));
            $end = strtotime((string) ($period['end'] ?? ''));
            if ($start === false || $end === false) {
                throw new GoogleError('freeBusy failed: unreadable time');
            }
            $busy[] = [$start, $end];
        }
        return $busy;
    }

    /** @return array<string, mixed>|null the event, or null when there is none with this id */
    public function getEvent(string $eventId): ?array
    {
        [$status, $body] = $this->api('GET', $this->eventsPath() . '/' . rawurlencode($eventId));
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw new GoogleError("events.get failed: HTTP $status");
        }
        return $body;
    }

    /** @param array<string, mixed> $event */
    public function insertEvent(array $event): void
    {
        [$status, $body] = $this->api('POST', $this->eventsPath(), $event);
        if ($status !== 200) {
            $reason = $body['error']['errors'][0]['reason'] ?? 'unknown';
            throw new GoogleError("events.insert failed: HTTP $status, $reason");
        }
    }

    /** How many future bookings made by this widget carry this phone hash. */
    public function upcomingFor(string $phoneHash, int $now): int
    {
        $count = 0;
        $page = '';
        for ($i = 0; $i < 5; $i++) {
            $query = [
                'privateExtendedProperty' => "bookingPhone=$phoneHash",
                'timeMin' => gmdate('Y-m-d\TH:i:s\Z', $now),
                'singleEvents' => 'true',
                'maxResults' => '100',
            ];
            if ($page !== '') {
                $query['pageToken'] = $page;
            }
            [$status, $body] = $this->api('GET', $this->eventsPath() . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
            if ($status !== 200 || !is_array($body['items'] ?? null)) {
                throw new GoogleError("events.list failed: HTTP $status");
            }
            foreach ($body['items'] as $item) {
                if (($item['status'] ?? '') !== 'cancelled') {
                    $count++;
                }
            }
            $page = $body['nextPageToken'] ?? '';
            if ($page === '') {
                break;
            }
        }
        return $count;
    }

    private function eventsPath(): string
    {
        return '/calendar/v3/calendars/' . rawurlencode($this->settings['calendar_id']) . '/events';
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function api(string $method, string $path, ?array $json = null, bool $retry = true): array
    {
        $headers = ['Authorization: Bearer ' . $this->token(), 'Accept: application/json'];
        $payload = null;
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $answer = self::http($method, rtrim($this->settings['api_base'], '/') . $path, $headers, $payload);
        // A cached token can stop working before it expires. A refused call did nothing, so sign in again once.
        if ($answer[0] === 401 && $retry) {
            $this->store->forgetToken();
            return $this->api($method, $path, $json, false);
        }
        return $answer;
    }

    private function token(): string
    {
        $key = json_decode((string) file_get_contents($this->settings['credentials_file']), true);
        if (!is_string($key['client_email'] ?? null) || !is_string($key['private_key'] ?? null)) {
            throw new GoogleError('Google sign-in failed: the credentials file is not a service account key.');
        }
        $now = time();
        $cacheKey = hash('sha256', $key['client_email'] . '|' . $this->settings['token_url'] . '|' . $key['private_key']);
        $cached = $this->store->readToken($cacheKey, $now);
        if ($cached !== null) {
            return $cached;
        }
        $encode = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $unsigned = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)) . '.' . $encode(json_encode([
            'iss' => $key['client_email'],
            'scope' => self::SCOPES,
            'aud' => $this->settings['token_url'],
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        if (!openssl_sign($unsigned, $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new GoogleError('Google sign-in failed: cannot sign with the private key in the credentials file.');
        }
        [$status, $body] = self::http('POST', $this->settings['token_url'], ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned . '.' . $encode($signature),
        ]));
        if ($status !== 200 || !is_string($body['access_token'] ?? null)) {
            $reason = is_string($body['error'] ?? null) ? $body['error'] : 'no token';
            throw new GoogleError("Google sign-in failed: HTTP $status, $reason");
        }
        $this->store->writeToken($cacheKey, $body['access_token'], $now + (int) ($body['expires_in'] ?? 3600));
        return $body['access_token'];
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function http(string $method, string $url, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($curl);
        if ($response === false) {
            throw new GoogleError('Cannot reach Google: ' . curl_error($curl));
        }
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $decoded = json_decode((string) $response, true);
        return [$status, is_array($decoded) ? $decoded : []];
    }
}
