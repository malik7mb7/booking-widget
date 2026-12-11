<?php

declare(strict_types=1);

namespace BookingWidget;

/** Reads the owner's config file, fills defaults and refuses anything unsafe or unclear. */
final class Config
{
    public const DAYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    private const DEFAULTS = [
        'owner_language' => 'ar',
        'phone_country' => 'JO',
        'closed_dates' => [],
        'slot_step_minutes' => 30,
        'buffer_minutes' => 0,
        'min_notice_minutes' => 120,
        'max_days_ahead' => 30,
        'allowed_origins' => [],
        'privacy_url' => '',
        'reminder_message' => [],
        'client_ip_header' => '',
        'arabic_months' => 'levant',
    ];

    private const LIMITS = [
        'slot_requests_per_ip_per_10_minutes' => 60,
        'booking_attempts_per_ip_per_hour' => 10,
        'requests_per_minute' => 300,
        'bookings_per_day' => 50,
        'upcoming_bookings_per_phone' => 3,
    ];

    private const GOOGLE = [
        'api_base' => 'https://www.googleapis.com',
        'token_url' => 'https://oauth2.googleapis.com/token',
    ];

    /** @return array<string, mixed> */
    public static function load(string $file, string $publicDir): array
    {
        if (!is_file($file)) {
            throw new \RuntimeException("Config file not found: $file");
        }
        $raw = require $file;
        if (!is_array($raw)) {
            throw new \RuntimeException('The config file must return an array.');
        }
        return self::validate($raw, $publicDir);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function validate(array $raw, string $publicDir): array
    {
        $fail = static function (string $message): never {
            throw new \RuntimeException("Config: $message");
        };
        $unknown = array_diff(array_keys($raw), array_keys(self::DEFAULTS), ['timezone', 'business', 'services', 'hours', 'limits', 'google', 'data_dir']);
        if ($unknown) {
            $fail('unknown setting: ' . implode(', ', $unknown));
        }
        // A wrong type here would pass this check and then break every request, so check the types first.
        foreach (['business', 'services', 'hours', 'limits', 'google', 'closed_dates', 'allowed_origins', 'reminder_message'] as $key) {
            if (array_key_exists($key, $raw) && !is_array($raw[$key])) {
                $fail("$key must be a list or a set of settings in [ ], not a single value.");
            }
        }
        foreach (['privacy_url', 'client_ip_header', 'owner_language', 'phone_country', 'arabic_months', 'data_dir'] as $key) {
            if (array_key_exists($key, $raw) && !is_string($raw[$key])) {
                $fail("$key must be text.");
            }
        }
        $c = array_merge(self::DEFAULTS, $raw);
        $c['limits'] = array_merge(self::LIMITS, $raw['limits'] ?? []);
        $c['google'] = array_merge(self::GOOGLE, $raw['google'] ?? []);

        if (!in_array($c['timezone'] ?? null, \DateTimeZone::listIdentifiers(), true)) {
            $fail('timezone must be an IANA name such as Asia/Amman.');
        }
        $outdated = Schedule::outdatedZoneData($c['timezone']);
        if ($outdated !== null) {
            $fail($outdated);
        }
        foreach ($c['reminder_message'] as $lang => $text) {
            if (!in_array($lang, ['ar', 'en'], true) || !self::text($text)) {
                $fail('reminder_message may only hold ar and en, each a non-empty text.');
            }
        }
        if (!preg_match('/^[A-Za-z0-9-]{0,64}$/D', $c['client_ip_header'])) {
            $fail('client_ip_header must be a header name such as CF-Connecting-IP, or empty.');
        }
        foreach (['ar', 'en'] as $lang) {
            if (!self::text($c['business']['name'][$lang] ?? null)) {
                $fail("business.name.$lang is required.");
            }
        }
        $whatsapp = $c['business']['whatsapp'] ?? '';
        if ($whatsapp !== '' && (!is_string($whatsapp) || !preg_match('/^\+[1-9]\d{7,14}$/D', $whatsapp))) {
            $fail('business.whatsapp must be empty or in international form, such as +962790000000.');
        }
        $c['business']['whatsapp'] = $whatsapp;

        if (!is_array($c['services'] ?? null) || $c['services'] === []) {
            $fail('services needs at least one entry.');
        }
        $ids = [];
        foreach ($c['services'] as $s) {
            $id = $s['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-z0-9_-]{1,40}$/D', $id) || isset($ids[$id])) {
                $fail('each service needs a unique id (a-z, 0-9, - and _).');
            }
            $ids[$id] = true;
            if (!self::text($s['name']['ar'] ?? null) || !self::text($s['name']['en'] ?? null)) {
                $fail("service $id needs name.ar and name.en.");
            }
            if (!is_int($s['minutes'] ?? null) || $s['minutes'] < 5 || $s['minutes'] > 720) {
                $fail("service $id: minutes must be a whole number from 5 to 720.");
            }
        }
        $c['services'] = array_values($c['services']);

        if (!is_array($c['hours'] ?? null) || array_diff(array_keys($c['hours']), self::DAYS)) {
            $fail('hours must use the keys ' . implode(', ', self::DAYS) . '.');
        }
        $time = '/^([01]\d|2[0-3]):[0-5]\d$/D';
        $closing = '/^(?:(?:[01]\d|2[0-3]):[0-5]\d|24:00)$/D'; // 24:00 is the end of the day
        foreach ($c['hours'] as $day => $ranges) {
            if (!is_array($ranges)) {
                $fail("hours.$day must be a list of ranges such as [['09:00', '13:00']].");
            }
            $previousEnd = '';
            foreach ($ranges as $range) {
                $from = is_array($range) && is_string($range[0] ?? null) ? $range[0] : '';
                $to = is_array($range) && is_string($range[1] ?? null) ? $range[1] : '';
                if (!preg_match($time, $from) || !preg_match($closing, $to) || $from >= $to || $from < $previousEnd) {
                    $fail("hours.$day: use ordered pairs such as ['09:00', '13:00'], without overlaps.");
                }
                $previousEnd = $to;
            }
        }
        foreach ((array) $c['closed_dates'] as $date) {
            // A date that does not exist would never match a day, and that day would stay open for booking.
            if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
                $fail('closed_dates entries must be real dates written like 2027-01-01.');
            }
        }
        $ranges = [
            'slot_step_minutes' => [5, 720],
            'buffer_minutes' => [0, 720],
            'min_notice_minutes' => [0, 43200],
            'max_days_ahead' => [1, 180],
        ];
        foreach ($ranges as $key => [$min, $max]) {
            if (!is_int($c[$key]) || $c[$key] < $min || $c[$key] > $max) {
                $fail("$key must be a whole number from $min to $max.");
            }
        }
        foreach ($c['limits'] as $key => $value) {
            if (!isset(self::LIMITS[$key]) || !is_int($value) || $value < 1) {
                $fail("limits.$key is unknown or is not a positive whole number.");
            }
        }
        if (!in_array($c['phone_country'], Phone::countries(), true)) {
            $fail('phone_country must be one of ' . implode(', ', Phone::countries()) . '.');
        }
        if (!in_array($c['owner_language'], ['ar', 'en'], true)) {
            $fail('owner_language must be ar or en.');
        }
        if (!in_array($c['arabic_months'], ['levant', 'standard'], true)) {
            $fail('arabic_months must be levant (كانون الثاني، شباط) or standard (يناير، فبراير).');
        }
        $origins = [];
        foreach ((array) $c['allowed_origins'] as $origin) {
            $normal = is_string($origin) ? self::origin($origin) : null;
            if ($normal === null) {
                $fail('allowed_origins entries must look like https://example.com (no path, no wildcard).');
            }
            $origins[] = $normal;
        }
        $c['allowed_origins'] = $origins;
        if ($c['privacy_url'] !== '' && !preg_match('#^https?://\S+$#D', (string) $c['privacy_url'])) {
            $fail('privacy_url must start with https:// or http://.');
        }

        if (!self::text($c['google']['calendar_id'] ?? null)) {
            $fail('google.calendar_id is required.');
        }
        if (strcasecmp(trim($c['google']['calendar_id']), 'primary') === 0) {
            $fail("google.calendar_id cannot be 'primary': for a service account that is its own hidden calendar, not yours. Use the calendar ID from the calendar's settings.");
        }
        foreach (['api_base', 'token_url'] as $key) {
            $url = parse_url((string) $c['google'][$key]);
            $scheme = $url['scheme'] ?? '';
            $local = in_array($url['host'] ?? '', ['127.0.0.1', 'localhost'], true);
            if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
                $fail("google.$key must use https.");
            }
        }
        $key = $c['google']['credentials_file'] ?? '';
        if (!is_string($key) || !is_file($key)) {
            $fail('google.credentials_file does not point to a file.');
        }
        if (!is_string($c['data_dir'] ?? null) || $c['data_dir'] === '') {
            $fail('data_dir is required.');
        }
        // Check the place before creating anything there.
        foreach (['google.credentials_file' => $key, 'data_dir' => $c['data_dir']] as $name => $path) {
            if (self::isInside($path, $publicDir)) {
                $fail("$name is inside the public folder, where anyone could download it. Move it outside the web root.");
            }
        }
        if (!is_dir($c['data_dir']) && !@mkdir($c['data_dir'], 0700, true) && !is_dir($c['data_dir'])) {
            $fail('data_dir does not exist and cannot be created.');
        }
        // In case the whole project ends up in a web root by mistake (works on Apache and LiteSpeed only).
        $deny = $c['data_dir'] . '/.htaccess';
        if (!is_file($deny)) {
            @file_put_contents($deny, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n");
        }
        return $c;
    }

    /**
     * An origin as browsers send it in the Origin header: lower case, no default port, no trailing dot.
     * The header is compared exactly, so 'https://Example.com:443' would otherwise refuse every booking.
     */
    private static function origin(string $origin): ?string
    {
        if (!preg_match('#^(https?)://([A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])(?::(\d{1,5}))?$#Di', $origin, $m)) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $host = rtrim(strtolower($m[2]), '.');
        if ($host === '' || $host === '[]') {
            return null;
        }
        $port = $m[3] ?? '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            return null;
        }
        if ($port === ($scheme === 'https' ? '443' : '80')) {
            $port = '';
        }
        return $scheme . '://' . $host . ($port === '' ? '' : ':' . (int) $port);
    }

    private static function isInside(string $path, string $dir): bool
    {
        $normalize = static function (string $p): string {
            // For a folder that does not exist yet, resolve the nearest parent that does.
            $rest = '';
            while (realpath($p) === false && dirname($p) !== $p) {
                $rest = '/' . basename($p) . $rest;
                $p = dirname($p);
            }
            $p = str_replace('\\', '/', (realpath($p) ?: $p) . $rest);
            return rtrim(DIRECTORY_SEPARATOR === '\\' ? strtolower($p) : $p, '/') . '/';
        };
        return str_starts_with($normalize($path), $normalize($dir));
    }

    private static function text(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
