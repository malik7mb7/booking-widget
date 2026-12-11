<?php

// Copy this file to config.php (next to the public folder, not inside it) and edit it.

return [
    // IANA time zone of the business. All opening hours are in this zone.
    'timezone' => 'Asia/Amman',

    'business' => [
        'name' => ['ar' => 'عيادة المثال', 'en' => 'Example Clinic'],
        // WhatsApp number of the business, international form. Empty string: no button after booking.
        'whatsapp' => '+962790000000',
    ],

    'services' => [
        ['id' => 'consultation', 'name' => ['ar' => 'استشارة', 'en' => 'Consultation'], 'minutes' => 30],
        ['id' => 'follow-up', 'name' => ['ar' => 'مراجعة', 'en' => 'Follow-up'], 'minutes' => 15],
    ],

    // Days: sun mon tue wed thu fri sat. A day that is not listed is closed. 24:00 means the end of the day.
    'hours' => [
        'sun' => [['09:00', '13:00'], ['14:00', '17:00']],
        'mon' => [['09:00', '13:00'], ['14:00', '17:00']],
        'tue' => [['09:00', '13:00'], ['14:00', '17:00']],
        'wed' => [['09:00', '13:00'], ['14:00', '17:00']],
        'thu' => [['09:00', '13:00']],
    ],
    'closed_dates' => [], // for example ['2027-01-01']

    'slot_step_minutes' => 30,   // a new time every 30 minutes
    'buffer_minutes' => 0,       // free time required before and after every appointment
    'min_notice_minutes' => 120, // no booking closer than this
    'max_days_ahead' => 30,

    'owner_language' => 'ar',    // language of the calendar event text: ar or en
    'phone_country' => 'JO',     // for numbers typed without a country code
    'arabic_months' => 'levant', // levant (كانون الثاني، شباط) or standard (يناير، فبراير)

    // Websites that may show the widget, if it is not on the same address as this server.
    'allowed_origins' => [], // for example ['https://example.com']
    'privacy_url' => '',     // link to your privacy policy, shown next to the consent box

    // Optional own reminder wording, by language. Placeholders: {name} {business} {service} {date} {time}
    'reminder_message' => [],

    'google' => [
        'calendar_id' => 'your-calendar-id@group.calendar.google.com',
        // The service account key file. Keep it outside the web root.
        'credentials_file' => __DIR__ . '/service-account.json',
    ],

    // Lock file, rate counters and the access token. Keep it outside the web root.
    'data_dir' => __DIR__ . '/data',

    'limits' => [
        'slot_requests_per_ip_per_10_minutes' => 60,
        'booking_attempts_per_ip_per_hour' => 10,
        'requests_per_minute' => 300,       // all visitors together
        'bookings_per_day' => 50,           // all visitors together, in a 24 hour window
        'upcoming_bookings_per_phone' => 3,
    ],

    // Only when the site is behind a proxy or CDN that puts the visitor address in a header,
    // for example 'CF-Connecting-IP'. Leave empty otherwise, or visitors can fake their address.
    'client_ip_header' => '',
];
