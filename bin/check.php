<?php

// Checks the config file and that Google lets the service account read the calendar.
// Usage: php bin/check.php [path/to/config.php]

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';

$file = $argv[1] ?? (getenv('BOOKING_CONFIG') ?: __DIR__ . '/../config.php');
try {
    foreach (['curl', 'openssl', 'json'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException("The PHP extension $extension is not enabled.");
        }
    }
    $config = BookingWidget\Config::load($file, __DIR__ . '/../public');
    echo "Config: OK\n";
    // Build what visitors will get, so a setting that only fails at booking time shows up here.
    $minutes = min(array_column($config['services'], 'minutes'));
    $dates = (new BookingWidget\Schedule($config, time()))->openDates($minutes);
    foreach (['ar', 'en'] as $lang) {
        $sample = ['service' => $config['services'][0], 'name' => 'Test', 'phone' => '+962790000123', 'note' => '', 'lang' => $lang];
        BookingWidget\Messages::event($config, $sample, new DateTimeImmutable('now', new DateTimeZone($config['timezone'])));
    }
    echo 'Schedule: OK, ' . count($dates) . ' open date(s) ahead, time zone ' . $config['timezone']
        . ' (PHP time zone data ' . timezone_version_get() . ")\n";
    $google = new BookingWidget\Google($config['google'], new BookingWidget\Store($config['data_dir']));
    $busy = $google->busy(time(), time() + 7 * 86400);
    echo 'Free/busy: OK, ' . count($busy) . " busy period(s) in the next 7 days\n";
    $google->upcomingFor(str_repeat('0', 64), time());
    echo "Events: OK, the service account can list events\n";
    echo "Writing is not tested. Make one test booking, then delete it from the calendar.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Problem: ' . $e->getMessage() . "\n");
    exit(1);
}
