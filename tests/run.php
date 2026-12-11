<?php

// Unit tests for the parts that need no network. Usage: php tests/run.php

declare(strict_types=1);

// Never over the web, in case the whole project ends up in a web root.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';

use BookingWidget\ApiError;
use BookingWidget\Config;
use BookingWidget\Input;
use BookingWidget\Messages;
use BookingWidget\Phone;
use BookingWidget\Schedule;
use BookingWidget\Store;

$passed = 0;
$failed = 0;
function check(string $name, mixed $actual, mixed $expected): void
{
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name\n  expected " . var_export($expected, true) . "\n  actual   " . var_export($actual, true) . "\n";
}

$dir = sys_get_temp_dir() . '/booking-widget-unit-' . bin2hex(random_bytes(6));
mkdir($dir . '/public', 0700, true);
file_put_contents($dir . '/key.json', '{}');

$raw = [
    'timezone' => 'Asia/Amman',
    'business' => ['name' => ['ar' => 'صالون المثال', 'en' => 'Example Salon'], 'whatsapp' => '+962790000000'],
    'services' => [['id' => 'cut', 'name' => ['ar' => 'قص شعر', 'en' => 'Haircut'], 'minutes' => 30]],
    'hours' => ['mon' => [['09:00', '11:00'], ['12:00', '13:00']], 'sun' => [['00:00', '05:00']]],
    'min_notice_minutes' => 0,
    'google' => ['calendar_id' => 'salon@example.com', 'credentials_file' => $dir . '/key.json'],
    'data_dir' => $dir . '/data',
];
$config = Config::validate($raw, $dir . '/public');

// --- Config ---
$problem = static function (array $change) use ($raw, $dir): string {
    try {
        Config::validate(array_replace($raw, $change), $dir . '/public');
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return 'accepted';
};
check('defaults filled', [$config['slot_step_minutes'], $config['limits']['upcoming_bookings_per_phone']], [30, 3]);
check('data folder created', is_dir($dir . '/data'), true);
check('data folder denies web access', str_contains((string) @file_get_contents($dir . '/data/.htaccess'), 'Require all denied'), true);
foreach ([
    'bad zone' => ['timezone' => 'Amman'],
    'unknown key' => ['opening_hours' => []],
    'no services' => ['services' => []],
    'duplicate ids' => ['services' => [$raw['services'][0], $raw['services'][0]]],
    'bad day' => ['hours' => ['monday' => []]],
    'overlapping ranges' => ['hours' => ['mon' => [['09:00', '12:00'], ['11:00', '13:00']]]],
    'reversed range' => ['hours' => ['mon' => [['12:00', '09:00']]]],
    'calendar primary' => ['google' => ['calendar_id' => 'Primary', 'credentials_file' => $dir . '/key.json']],
    'opening at 24:00' => ['hours' => ['mon' => [['24:00', '24:00']]]],
    'time with newline' => ['hours' => ['mon' => [["09:00\n", '12:00']]]],
    'whatsapp without plus' => ['business' => ['name' => $raw['business']['name'], 'whatsapp' => '0790000000']],
    'wildcard origin' => ['allowed_origins' => ['*']],
    'zero limit' => ['limits' => ['bookings_per_day' => 0]],
    'misspelled limit' => ['limits' => ['booking_per_day' => 5]],
    'plain http to Google' => ['google' => $raw['google'] + ['api_base' => 'http://example.com']],
    'key in public folder' => ['google' => ['calendar_id' => 'x', 'credentials_file' => $dir . '/public/key.json']],
    'data in public folder' => ['data_dir' => $dir . '/public/data'],
    'data climbs back into public' => ['data_dir' => $dir . '/data/../public/new/data'],
    // Wrong types used to pass here and then break every request (or every booking) with a TypeError.
    'closed dates as one text' => ['closed_dates' => '2027-01-01'],
    'origins as one text' => ['allowed_origins' => 'https://example.com'],
    'reminder text not a text' => ['reminder_message' => ['ar' => ['x']]],
    'reminder in an unknown language' => ['reminder_message' => ['fr' => 'Bonjour']],
    'header name not a text' => ['client_ip_header' => ['CF-Connecting-IP']],
    'header name with a colon' => ['client_ip_header' => 'X-Real-IP: 1'],
    'limits not a list' => ['limits' => 5],
    'google not a list' => ['google' => 'x'],
    'privacy url not a text' => ['privacy_url' => ['https://example.com']],
    'day hours as one range' => ['hours' => ['mon' => '09:00-17:00']],
    'range times not texts' => ['hours' => ['mon' => [[900, 1700]]]],
    'impossible closed date' => ['closed_dates' => ['2027-02-31']],
    'closed date in month 13' => ['closed_dates' => ['2027-13-01']],
    'unknown Arabic month names' => ['arabic_months' => 'gulf'],
    'origin with a path' => ['allowed_origins' => ['https://example.com/shop']],
] as $name => $change) {
    if ($name === 'key in public folder') {
        file_put_contents($dir . '/public/key.json', '{}');
    }
    check("config refuses: $name", str_starts_with($problem($change), 'Config: '), true);
}
check('own reminder texts accepted', $problem(['reminder_message' => ['en' => 'See you {date}']]), 'accepted');
check('proxy header accepted', $problem(['client_ip_header' => 'CF-Connecting-IP']), 'accepted');
$origins = Config::validate(array_replace($raw, ['allowed_origins' => ['https://Example.COM:443', 'HTTP://shop.example.:80', 'http://shop.example:8080', 'https://[2001:DB8::1]']]), $dir . '/public')['allowed_origins'];
check('origins are written as browsers send them', $origins, ['https://example.com', 'http://shop.example', 'http://shop.example:8080', 'https://[2001:db8::1]']);
check('closed date on 29 February of a leap year', $problem(['closed_dates' => ['2028-02-29']]), 'accepted');
check('Arabic month names default', $config['arabic_months'], 'levant');
check('nothing created inside public', is_dir($dir . '/public/data') || is_dir($dir . '/public/new'), false);

// --- Schedule ---
$at = static fn (string $time): int => (new DateTimeImmutable($time))->getTimestamp();
$times = static fn (array $slots): array => array_map(static fn (array $s): string => $s['start']->format('H:i'), $slots);
$now = $at('2027-03-01T00:00:00+03:00'); // a Monday
$schedule = new Schedule($config, $now);
check('hours with a break', $times($schedule->slots('2027-03-01', 30)), ['09:00', '09:30', '10:00', '10:30', '12:00', '12:30']);
check('long service must end before closing', $times($schedule->slots('2027-03-01', 90)), ['09:00', '09:30']);
check('offset is the business one', $schedule->slots('2027-03-01', 30)[0]['start']->format('c'), '2027-03-01T09:00:00+03:00');
check('day without hours', $schedule->slots('2027-03-02', 30), []);
check('past date', $schedule->slots('2027-02-22', 30), []);
check('beyond max_days_ahead', $schedule->slots('2027-04-05', 30), []);
check('impossible date', $schedule->slots('2027-02-30', 30), []);
check('closed date', (new Schedule(['closed_dates' => ['2027-03-01']] + $config, $now))->slots('2027-03-01', 30), []);
check('minimum notice', $times((new Schedule(['min_notice_minutes' => 60] + $config, $at('2027-03-01T09:10:00+03:00')))->slots('2027-03-01', 30)), ['10:30', '12:00', '12:30']);
check('today is the business date, not the UTC date', (new Schedule($config, $at('2027-02-28T22:30:00Z')))->today()->format('Y-m-d'), '2027-03-01');
check('open dates are Mondays and Sundays', array_slice($schedule->openDates(30), 0, 3), ['2027-03-01', '2027-03-07', '2027-03-08']);

// Daylight saving: Europe/London jumps from 01:00 to 02:00 on 28 March 2027 and repeats 01:00-02:00 on 31 October 2027.
$london = ['timezone' => 'Europe/London'] + $config;
$spring = (new Schedule($london, $at('2027-03-20T00:00:00Z')))->slots('2027-03-28', 30);
check('spring: the missing hour is not offered', $times($spring), ['00:00', '00:30', '02:00', '02:30', '03:00', '03:30', '04:00', '04:30']);
check('spring: offsets change across the jump', [$spring[0]['start']->format('P'), $spring[2]['start']->format('P')], ['+00:00', '+01:00']);
check('spring: the end is 30 real minutes later', $spring[1]['end']->getTimestamp() - $spring[1]['start']->getTimestamp(), 1800);
$autumn = (new Schedule($london, $at('2027-10-25T00:00:00Z')))->slots('2027-10-31', 30);
$stamps = array_map(static fn (array $s): int => $s['start']->getTimestamp(), $autumn);
check('autumn: no time is offered twice', count($stamps), count(array_unique($stamps)));
check('autumn: each wall time once', $times($autumn), array_values(array_unique($times($autumn))));

// Old time zone data (before tz 2022f) still gives Amman and Damascus +02:00 in winter.
check('current time zone data passes', [Schedule::outdatedZoneData('Asia/Amman'), Schedule::outdatedZoneData('Asia/Riyadh')], [null, null]);
check('outdated time zone data is named', str_contains((string) Schedule::outdatedZoneData('Asia/Amman', ['Asia/Amman' => '+02:00']), 'one hour off'), true);

check('free: touching the end of a busy period', Schedule::isFree(200, 300, [[100, 200]], 0), true);
check('free: overlapping by one second', Schedule::isFree(199, 300, [[100, 200]], 0), false);
check('free: buffer before', Schedule::isFree(200, 300, [[100, 200]], 60), false);
check('free: buffer after', Schedule::isFree(0, 100, [[130, 200]], 60), false);
check('free: busy inside the slot', Schedule::isFree(0, 100, [[40, 50]], 0), false);

$late = Config::validate(array_replace($raw, ['hours' => ['mon' => [['22:00', '24:00']]]]), $dir . '/public');
check('closing at 24:00', $times((new Schedule($late, $now))->slots('2027-03-01', 30)), ['22:00', '22:30', '23:00', '23:30']);
check('closing at 24:00: the last end is midnight', (new Schedule($late, $now))->slots('2027-03-01', 30)[3]['end']->format('Y-m-d H:i'), '2027-03-02 00:00');

// --- Input ---
$good = [
    'service' => 'cut', 'start' => '2027-03-01T09:00:00+03:00', 'name' => '  سارة   الأحمد ', 'phone' => '٠٧٩ ٠٠٠ ٠١٢٣',
    'note' => "أول زيارة\nشكراً", 'lang' => 'ar', 'consent' => true, 'requestId' => 'abcdef0123456789',
];
$clean = Input::booking($good, $config);
check('name is tidied', $clean['name'], 'سارة الأحمد');
check('Arabic digits in the phone', $clean['phone'], '+962790000123');
check('note becomes one line', $clean['note'], 'أول زيارة شكراً');
$field = static function (array $change) use ($good, $config): string {
    try {
        Input::booking(array_replace($good, $change), $config);
    } catch (ApiError $e) {
        return $e->field ?? '(none)';
    }
    return 'accepted';
};
foreach (["O'Neil", 'Jean-Paul', 'Dr. Ali', 'مُحَمَّد', 'عبد الله', 'J. R. Smith'] as $name) {
    check("name allowed: $name", $field(['name' => $name]), 'accepted');
}
foreach (['', 'A', '12345', '..', '<b>Sara</b>', 'Sara http://x', 'www.evil', 'evil.com', 'Sara=HYPERLINK', str_repeat('ا', 61)] as $name) {
    check("name refused: $name", $field(['name' => $name]), 'name');
}
foreach (['see http://evil.example', 'visit evil.com now', 'www.evil', '<a href=x>', str_repeat('ا', 301)] as $note) {
    check('note refused: ' . substr($note, 0, 30), $field(['note' => $note]), 'note');
}
foreach ([
    'evil.shop/pay', 'secure-wa.site', 'go to 192.168.10.5 now', '١٩٢.١٦٨.١٠.٥', 'bit.do/x', 't.co', 'موقع.عربي', 'مثال.السعودية', 'evil。com', 'evil．com',
    "evil.\u{00AD}com", "evil\u{200D}.com", 'evil.cَom', 'javascript:alert(1)', 'JavaScript :x', 'data:text/html,x', 'mailto:a', 'http:evil', 'x@evil.zip',
    'evil.xn--p1ai', 'http://[2001:db8::1]', '2001:db8:0:1::1',
] as $note) {
    check("note with a link refused: $note", $field(['note' => $note]), 'note');
}
foreach ([
    'أول زيارة. شكراً.', 'Room 2.5, e.g. after 10:30.', 'من 10:00 إلى 11:00', 'Date 1.2.2027', 'Note: first visit', 'I have data: none', 'No.12',
] as $note) {
    check("ordinary note allowed: $note", $field(['note' => $note]), 'accepted');
}
foreach (['g.page', 'wa.me', 'مثال.عربي'] as $name) {
    check("name with a link refused: $name", $field(['name' => $name]), 'name');
}
check('note of 300 letters', $field(['note' => str_repeat('ا', 300)]), 'accepted');
check('direction override characters are removed', Input::booking(['name' => "Sara\u{202E} Ali"] + $good, $config)['name'], 'Sara Ali');
check('invalid UTF-8 name', $field(['name' => "Sa\xff\xfera"]), 'name');
check('invalid UTF-8 note', Input::booking(['note' => "x\xff"] + $good, $config)['note'], '');
check('phone', $field(['phone' => '0600000000']), 'phone');
check('no consent', $field(['consent' => 'yes']), 'consent');
check('array instead of text', $field(['name' => ['x']]), 'name');
check('unknown service', $field(['service' => 'nails']), 'service');
check('start without offset', $field(['start' => '2027-03-01T09:00:00']), 'start');
check('language', $field(['lang' => 'fr']), 'lang');
check('short request id', $field(['requestId' => 'abc']), 'requestId');
check('request id with newline', $field(['requestId' => "abcdef0123456789\n"]), 'requestId');
check('trap field', $field(['website' => 'x']), '(none)');

// --- Phone (cases from arabic-kit) ---
foreach ([
    ['0790000123', 'JO', '+962790000123'], ['+962 79 000 0123', 'SA', '+962790000123'], ['00962790000123', 'JO', '+962790000123'],
    ['962790000123', 'JO', '+962790000123'], ['+96209 90000123', 'JO', null], ['0500000123', 'SA', '+966500000123'],
    ['0990000123', 'SY', '+963990000123'], ['71 000 123', 'LB', '+96171000123'], ['50000123', 'KW', '+96550000123'],
    ['+12025550123', 'JO', null], ['0790000123a', 'JO', null], ['', 'JO', null],
] as [$input, $country, $expected]) {
    check("phone $input ($country)", Phone::toE164($input, $country), $expected);
}

// --- Messages ---
$start = new DateTimeImmutable('2027-03-01T09:00:00+03:00');
check('Arabic date', Messages::date($start, 'ar'), 'الإثنين 1 آذار 2027');
check('English date', Messages::date($start, 'en'), 'Monday 1 March 2027');
check('Arabic date with standard month names', Messages::date($start, 'ar', 'standard'), 'الإثنين 1 مارس 2027');
$standard = Messages::event(['arabic_months' => 'standard'] + $config, $clean, $start);
check('reminder uses the configured month names', str_contains(rawurldecode($standard['description']), 'الإثنين 1 مارس 2027'), true);
$event = Messages::event($config, $clean, $start);
check('summary', $event['summary'], 'قص شعر - سارة الأحمد');
preg_match('#https://wa\.me/(\d+)\?text=(\S+)$#', $event['description'], $m);
check('reminder goes to the customer', $m[1] ?? '', '962790000123');
check('reminder text', rawurldecode($m[2] ?? ''), 'مرحباً سارة الأحمد، نذكّركم بموعدكم لدى صالون المثال يوم الإثنين 1 آذار 2027 الساعة 09:00 (قص شعر). إذا رغبتم في تغيير الموعد، يرجى الرد على هذه الرسالة.');
$custom = Messages::event(['reminder_message' => ['en' => 'See you {date} {time}, {name} & co?'], 'owner_language' => 'en'] + $config, ['lang' => 'en'] + $clean, $start);
check('custom reminder is encoded', str_contains($custom['description'], 'text=See%20you%20Monday%201%20March%202027%2009%3A00%2C%20') && str_ends_with($custom['description'], '%20%26%20co%3F'), true);
check('no business number, no button', Messages::confirmationLink(['business' => ['whatsapp' => ''] + $config['business']] + $config, $clean, $start), null);
check('confirmation goes to the business', str_starts_with((string) Messages::confirmationLink($config, $clean, $start), 'https://wa.me/962790000000?text='), true);

// --- Store ---
$store = new Store($dir . '/data');
check('limit', [$store->allow('k', 2, 60, 1000), $store->allow('k', 2, 60, 1001), $store->allow('k', 2, 60, 1002)], [true, true, false]);
check('limit resets after the window', $store->allow('k', 2, 60, 1060), true);
check('count', [$store->count('k', 1061), $store->count('k', 5000)], [1, 0]);
// A flood of visitors must not push the shared counters out.
check('daily counter set', $store->allow('bookings', 5, 86400, 1000), true);
check('shared counter set', $store->allow('all', 9, 60, 1000), true);
$flood = [];
for ($i = 0; $i < 20001; $i++) {
    $flood["slots:$i"] = [1, 90000];
}
file_put_contents($dir . '/data/counters.json', json_encode($flood));
$store->allow('slots:last', 5, 600, 1000);
check('visitor counters are trimmed', count((array) json_decode(file_get_contents($dir . '/data/counters.json'))), 20000);
check('shared counters survive the flood', [$store->count('bookings', 1001), $store->count('all', 1001)], [1, 1]);
check('hash is stable and hides the value', $store->hash('x') === $store->hash('x') && !str_contains($store->hash('+962790000123'), '962790000123'), true);
$store->writeToken('a', 'secret-token', 5000);
check('token cache', [$store->readToken('a', 1000), $store->readToken('b', 1000), $store->readToken('a', 4950)], ['secret-token', null, null]);
$held = fopen($dir . '/data/booking.lock', 'c+');
flock($held, LOCK_EX);
try {
    $store->withBookingLock(static fn (): bool => true, 0.2);
    check('a held lock gives busy', 'ran', 'busy');
} catch (ApiError $e) {
    check('a held lock gives busy', [$e->status, $e->error], [503, 'busy']);
}
fclose($held);
check('lock is free again', $store->withBookingLock(static fn (): int => 7, 0.2), 7);

// A failed write (full disk or quota) must keep the old counts. An empty file would lift every limit.
mkdir($dir . '/data/global.json.tmp');
try {
    $store->allow('bookings', 5, 86400, 1001);
    check('a failed write is reported', 'no error', 'error');
} catch (RuntimeException $e) {
    check('a failed write is reported', str_contains($e->getMessage(), 'global.json'), true);
}
rmdir($dir . '/data/global.json.tmp');
check('a failed write keeps the old counts', (new Store($dir . '/data'))->count('bookings', 1001), 1);
check('no temporary file is left', glob($dir . '/data/*.tmp'), []);
file_put_contents($dir . '/data/counters.json', '{"slots:x":[1,90');
$log = ini_set('error_log', $dir . '/php.log');
check('a cut file starts again empty', $store->count('slots:x', 1000), 0);
ini_set('error_log', (string) $log);
check('a cut file is logged', str_contains((string) file_get_contents($dir . '/php.log'), 'counters.json could not be read'), true);
unlink($dir . '/php.log');

// Recent bookings block their time even before Google's free/busy answer shows them.
$store->rememberBooking(5000, 6800, 'event1', 1000);
$store->rememberBooking(9000, 9600, 'event2', 1000);
check('recent bookings are remembered', $store->recentBookings(1100), [[5000, 6800, 'event1'], [9000, 9600, 'event2']]);
check('recent bookings are forgotten after a while', $store->recentBookings(1000 + Store::RECENT_SECONDS), []);
$store->rememberBooking(1200, 1300, 'event3', 1000);
check('a booking that has ended is not kept', $store->recentBookings(1400), [[5000, 6800, 'event1'], [9000, 9600, 'event2']]);
file_put_contents($dir . '/data/recent.json', '[[1,2],"x",{"a":1},[5000,6800,"9","e"],[5000,6800,9000,7]]');
check('unreadable recent entries are ignored', $store->recentBookings(1000), []);

$remove = static function (string $path) use (&$remove): void {
    foreach (is_dir($path) ? array_diff(scandir($path), ['.', '..']) : [] as $entry) {
        $remove("$path/$entry");
    }
    is_dir($path) ? rmdir($path) : unlink($path);
};
$remove($dir);

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
