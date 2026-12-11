# booking-widget

An appointment booking widget for small businesses: one line on your site, Arabic (RTL) and English, Google Calendar as the diary, WhatsApp reminder links.

```html
<script src="https://booking.example.com/widget.js" defer></script>
```

> **Status: version 0.1.0. It has never been run against Google.** All calendar tests use a local fake server written from Google's documentation. Test it with your own calendar, including one real booking, before you give it to customers.

**Reminders are not automatic.** Each calendar event holds a WhatsApp click-to-chat link with the reminder text already written. You open the event, tap the link and press send. Automatic sending needs the paid WhatsApp Business Platform, which this project does not use.

## What it does

- Your visitor picks a service, a date and a free time, then enters a name and a mobile number.
- The booking becomes an event in your Google Calendar. Any time marked busy in that calendar is not offered.
- After booking, the visitor can tap a button to send you a WhatsApp message, if you set a business number.
- You set services, weekly hours with breaks, closed dates, a buffer, minimum notice and how far ahead people can book.
- The server is one PHP folder with no database, no cron job and no Composer packages.

## Who it suits

It suits a business with **one diary**, such as one practitioner or one chair, that has its own website on PHP hosting and takes customers from Jordan, the Levant or the Gulf.

Another tool may fit you better:

- **[Easy!Appointments](https://easyappointments.org/)** (GPL-3.0) is a mature, self-hosted booking application with Google Calendar sync, more than 40 languages including Arabic, and an embeddable booking page. It needs PHP 8.2 or newer, MySQL and a cron job. Look at it first if you have several staff.
- **[Google Calendar appointment schedules](https://support.google.com/calendar/answer/10729749)** give you a Google-hosted booking page with embed code and nothing to install. Some features need a paid Google plan, and there is no WhatsApp step.

## Requirements

| Where | Needs |
|---|---|
| Your host | PHP 8.1 or newer with the `curl`, `openssl` and `json` extensions, HTTPS, and a folder PHP can write to. For `Asia/Amman` or `Asia/Damascus`, PHP's time zone data must be from late 2022 or newer; the server refuses to start with older data, which would put appointments one hour off. |
| Google | A Google Cloud project, a service account key and a Google Calendar. |
| Your computer (demo and tests only) | Node.js 22 or newer and PHP with `curl` and `openssl`. |

## Quick start: try the demo

The demo runs on your computer with a fake calendar. It needs no Google account. Download or clone this repository, then run this in its folder:

```bash
npm run demo
```

```text
> booking-widget@0.1.0 demo
> node scripts/demo.mjs

Demo: http://127.0.0.1:8080/demo.html   (English: add ?lang=en)
This is a fake calendar: bookings are kept in memory and nothing is sent to Google. Press Ctrl+C to stop.
```

Open the address in a browser. The demo has two services, is open 09:00 to 17:00 every day (Asia/Amman) and asks for 60 minutes of notice.

To use another port, set `PORT`: `PORT=9000 npm run demo` in a Unix shell, or `$env:PORT=9000; npm run demo` in PowerShell. If the port is taken, the demo says so and stops. If PHP is not on your `PATH`, set `PHP_BINARY` to its full path.

## Install on your host

1. Upload the project to a folder **outside** the web root. `public/demo.html`, `scripts/` and `tests/` are only for trying the project: leave them out, or delete `demo.html` after uploading.
2. Point a subdomain, for example `booking.example.com`, at its `public/` folder.
3. Copy `config.example.php` to `config.php`, next to `public/`, and edit it.
4. Do the [Google setup](#google-setup) and put the key file next to `config.php`.
5. Run `php bin/check.php`.
6. [Add the widget](#usage) to your page and make one test booking.

The layout should look like this:

```text
booking/                  not reachable from the web
├── public/               web root of booking.example.com
├── src/
├── bin/
├── data/                 created by the server
├── config.php
└── service-account.json
```

**Keep `config.php`, the key file and `data/` outside every web root.** The server refuses to start if the key file or `data/` is inside `public/`, but it cannot tell whether you uploaded the whole folder into another web root. For that mistake, `.htaccess` files block `config.php`, `.json` files and `data/` on Apache and LiteSpeed. They do nothing on nginx. Do not rely on them.

By default, `public/api.php` looks for `src/` and `config.php` in the folder above it. To use a folder such as `public_html/booking` instead of a subdomain, copy the contents of `public/` there and set `$app` in that `api.php` to the full path of the project folder. The server then checks the location of the key file and `data/` against that folder only. To keep the config file elsewhere, set the `BOOKING_CONFIG` environment variable to its path.

## Google setup

These console steps follow Google's documentation. **We have not walked through them ourselves**, so labels on screen may differ.

1. In the [Google Cloud console](https://console.cloud.google.com/), create a project.
2. Enable the **Google Calendar API** for that project.
3. Create a **service account**, then create a **JSON key** for it and download the file.
4. In Google Calendar, open the settings of the calendar you want to use. Share it with the service account's email address and choose **Make changes to events**.
5. Copy the **Calendar ID** from the same settings page into `google.calendar_id` in `config.php`.
6. Set `google.credentials_file` to the key file.
7. Check the result:

```bash
php bin/check.php
```

When it works (this output is from the local fake server):

```text
Config: OK
Schedule: OK, 21 open date(s) ahead, time zone Asia/Amman (PHP time zone data 2023.3)
Free/busy: OK, 0 busy period(s) in the next 7 days
Events: OK, the service account can list events
Writing is not tested. Make one test booking, then delete it from the calendar.
```

When the calendar ID is wrong or the calendar is not shared:

```text
Config: OK
Schedule: OK, 21 open date(s) ahead, time zone Asia/Amman (PHP time zone data 2023.3)
Problem: freeBusy failed: HTTP 200, notFound
```

Good to know:

- Google Cloud organizations created on or after 3 May 2024 block service account key creation by default (`iam.disableServiceAccountKeyCreation`). An organization policy administrator has to allow it.
- Run `check.php` as the same system user as your web server. It can create `data/` and a token file that only that user can read.
- Calendar API use is free within Google's published quotas. Google has announced billing changes for 2027, so check the current terms.
- Customers do not get a Google invitation. A service account cannot add them as guests without extra domain-wide permissions.

## Usage

Put this line where you want the booking form to appear:

```html
<script src="https://booking.example.com/widget.js" defer></script>
```

The widget uses the page language (`<html lang="ar">` gives Arabic and right-to-left, anything else gives English). It calls `api.php` next to `widget.js`. If you place the script in `<head>`, the form appears at the end of the page.

| Attribute | Value | Default |
|---|---|---|
| `data-lang` | `ar` or `en` | The page language |
| `data-target` | A CSS selector of the element to fill | A new element after the script |
| `data-api` | Full address of `api.php` | `api.php` next to `widget.js` |

```html
<div id="booking"></div>
<script src="https://booking.example.com/widget.js" data-lang="en" data-target="#booking" defer></script>
```

### Your site is on another address

If the page with the widget is not on the same address as the server, list that page's origin in `config.php`:

```php
'allowed_origins' => ['https://example.com', 'https://www.example.com'],
```

Write each origin exactly, with no path and no trailing slash. If an origin is missing, the widget shows "No connection. Please check your internet and try again." The server error log then names the refused address.

### Colours and font

Set these CSS custom properties on your page:

```css
:root {
  --booking-accent: #0f766e;
  --booking-radius: 4px;
}
```

| Property | Changes | Default |
|---|---|---|
| `--booking-accent` | Buttons, links, focus outline | `#175cd3` |
| `--booking-accent-text` | Text on filled buttons | `#fff` |
| `--booking-background` | Box and field background | `#fff` |
| `--booking-text` | Text colour | `#1d2939` |
| `--booking-border` | Box and field borders | `#d0d5dd` |
| `--booking-error` | Error messages | `#b42318` |
| `--booking-radius` | Corner radius of the box | `12px` |
| `--booking-font` | Font family | `system-ui, "Segoe UI", Tahoma, Arial, sans-serif` |

### What you get in your calendar

A booking made with `owner_language` set to `en` writes an event titled `Haircut - Sara Ahmad` with this description:

```text
Booked on the website
Service: Haircut
Name: Sara Ahmad
Phone: +962790000123
Note: First visit

To send a WhatsApp reminder, open this link and press send:
https://wa.me/962790000123?text=Hello%20Sara%20Ahmad%2C%20this%20is%20a%20reminder%20of%20your%20appointment%20with%20Example%20Salon%20on%20Sunday%2013%20December%202026%20at%2010%3A00%20%28Haircut%29.%20To%20change%20it%2C%20please%20reply%20to%20this%20message.
```

The reminder is written in the language the customer used. The rest of the event uses `owner_language`.

To cancel or move an appointment, delete or move the event in Google Calendar. Tell the customer yourself.

### Two things to check in your calendar

- **All-day events are shown as "Free" by default, and then they do not block bookings.** For a holiday, set the event to "Busy" or add the date to `closed_dates`.
- Alerts before an appointment come from your calendar's notification settings, not from this app.

## Settings

All settings are in `config.php`. [config.example.php](config.example.php) is a complete example. An unknown top-level setting or limit, or a value of the wrong type, is refused.

| Setting | Meaning | Default |
|---|---|---|
| `timezone` | IANA time zone of the business, such as `Asia/Amman` | Required |
| `business.name` | Business name, with `ar` and `en` | Required |
| `business.whatsapp` | Your number as `+962790000000`, or empty for no button | Empty |
| `services` | List of `id`, `name.ar`, `name.en` and `minutes` (5 to 720) | Required |
| `hours` | Opening ranges per day, `sun` to `sat`. A day not listed is closed. A range may end at `24:00` | Required |
| `closed_dates` | Dates such as `2027-01-01`. A date that does not exist, such as `2027-02-31`, is refused | `[]` |
| `slot_step_minutes` | Gap between offered start times (5 to 720) | `30` |
| `buffer_minutes` | Free time required before and after an appointment (0 to 720) | `0` |
| `min_notice_minutes` | Earliest booking from now (0 to 43200) | `120` |
| `max_days_ahead` | How far ahead people can book (1 to 180) | `30` |
| `owner_language` | Language of the calendar event: `ar` or `en` | `ar` |
| `phone_country` | Country for numbers typed without a country code | `JO` |
| `arabic_months` | Arabic month names: `levant` (كانون الثاني، شباط) or `standard` (يناير، فبراير), in the widget and in the event | `levant` |
| `allowed_origins` | Other website addresses that may use the widget, such as `https://example.com`. Upper case, a default port (`:443`) and a final dot are removed, so they match what browsers send | `[]` |
| `privacy_url` | Privacy policy link next to the consent box | Empty |
| `reminder_message` | Your own reminder text for `ar` and/or `en` | Built-in text |
| `google.calendar_id` | ID of the calendar. `primary` is refused: for a service account it means its own calendar, not yours | Required |
| `google.credentials_file` | Path to the JSON key | Required |
| `data_dir` | Folder for the lock, counters and token | Required |
| `client_ip_header` | Visitor address header set by your proxy or CDN | Empty |

`reminder_message` accepts the placeholders `{name}`, `{business}`, `{service}`, `{date}` and `{time}`.

The `limits` settings:

| Limit | Meaning | Default |
|---|---|---|
| `slot_requests_per_ip_per_10_minutes` | Requests per visitor, counted separately for `config` and `slots` | `60` |
| `booking_attempts_per_ip_per_hour` | Booking attempts per visitor, including failed ones | `10` |
| `requests_per_minute` | All visitors together | `300` |
| `bookings_per_day` | New bookings from all visitors in a 24-hour window | `50` |
| `upcoming_bookings_per_phone` | Future bookings per mobile number | `3` |

## API

The widget talks only to `api.php`. All answers are JSON.

| Request | Returns |
|---|---|
| `GET api.php?action=config` | Business name, time zone, services, open dates, privacy link |
| `GET api.php?action=slots&service=ID&date=YYYY-MM-DD` | Free times on that date |
| `POST api.php?action=book` | The booking result |

You can try these against the demo. The examples use the default port 8080 and a Unix shell. Pick a date from the `dates` list of your own run.

```bash
curl "http://127.0.0.1:8080/api.php?action=config"
```

```json
{"business":{"ar":"صالون المثال","en":"Example Salon"},"timezone":"Asia/Amman","services":[{"id":"cut","name":{"ar":"قص شعر","en":"Haircut"},"minutes":30},{"id":"color","name":{"ar":"صبغة","en":"Colouring"},"minutes":90}],"dates":["2026-12-11","2026-12-12","2026-12-13","2026-12-14","2026-12-15","2026-12-16","2026-12-17","2026-12-18","2026-12-19","2026-12-20","2026-12-21"],"privacyUrl":""}
```

```bash
curl "http://127.0.0.1:8080/api.php?action=slots&service=cut&date=2026-12-13"
```

The answer, shortened here to the first three of its times:

```json
{"date":"2026-12-13","slots":[{"start":"2026-12-13T09:00:00+03:00","time":"09:00"},{"start":"2026-12-13T09:30:00+03:00","time":"09:30"},{"start":"2026-12-13T10:00:00+03:00","time":"10:00"}]}
```

```bash
curl -X POST "http://127.0.0.1:8080/api.php?action=book" \
  -H "Content-Type: application/json" \
  -d '{"service":"cut","start":"2026-12-13T10:00:00+03:00","name":"Sara Ahmad","phone":"0790000123","note":"","lang":"en","consent":true,"requestId":"example-request-0001"}'
```

```json
{"ok":true,"start":"2026-12-13T10:00:00+03:00","whatsappUrl":"https://wa.me/962790000000?text=Hello%2C%20I%20booked%20an%20appointment%3A%20Haircut%20on%20Sunday%2013%20December%202026%20at%2010%3A00%2C%20under%20the%20name%20Sara%20Ahmad."}
```

A new booking answers `201`. Sending the same request again answers `200` and creates no second event. The same time with another `requestId` answers `409`:

```json
{"error":"slot_taken"}
```

A wrong phone number answers `400`:

```json
{"error":"invalid_input","field":"phone"}
```

Booking fields:

| Field | Rule |
|---|---|
| `service` | A service `id` |
| `start` | Exactly as `slots` returned it |
| `name` | 2 to 60 characters: letters, spaces, `.`, `'` and `-`. No digits, and nothing like `word.word` |
| `phone` | A mobile number from a listed country. Arabic digits are accepted |
| `note` | Up to 300 characters. May be empty. Refused: `<`, `>`, anything like `word.word` (any language or ending), IP addresses and schemes such as `javascript:`. Leave a space after a full stop |
| `lang` | `ar` or `en` |
| `consent` | `true` |
| `requestId` | 16 to 64 letters, digits or `-`. Reuse it when you retry |
| `website` | Leave empty or leave out. It is a trap for form-filling bots |

The body must be sent as `application/json` and be at most 8192 bytes.

Error codes:

| Status | `error` | Meaning |
|---|---|---|
| 400 | `invalid_input` | A value was refused. `field` names it when possible |
| 403 | `forbidden_origin` | The calling website is not in `allowed_origins`, or a browser sent a cross-site request without an `Origin` |
| 404 | `not_found` | Unknown `action` |
| 405 | `method_not_allowed` | Wrong HTTP method |
| 409 | `slot_taken` | The time is not available |
| 409 | `already_booked` | This `requestId` already booked this time with another name or note |
| 413 | `too_large` | The body is too big |
| 415 | `unsupported_media_type` | The body is not declared as JSON |
| 429 | `rate_limited` | Too many requests |
| 429 | `daily_limit` | The daily booking cap is reached |
| 429 | `too_many_bookings` | This number has the maximum number of upcoming bookings |
| 500 | `server_error` | Configuration or server problem. See the PHP error log |
| 502 | `calendar_unavailable` | Google could not be reached or gave an unexpected answer. See the PHP error log |
| 503 | `busy` | Another booking held the lock for too long |

## Double booking

The server takes one file lock, checks that the time is free, then creates the event. Google does not promise that its free/busy answer shows a new event at once, so the server also remembers each new booking's time for 10 minutes and treats it as busy, unless the event has been deleted in the meantime. Two visitors cannot get the same time through the widget. A retried request does not create a second event and still answers with success, even when the time is too close to be offered again.

This has limits:

- It works on **one server with a local disk**, not across several servers.
- It cannot stop you, or another tool, from adding an event to the calendar at the same moment.

## Abuse limits

The server limits requests per visitor and for everyone together, caps bookings per day and upcoming bookings per number, checks input, includes a hidden trap field and refuses calls from other websites' pages.

These reduce abuse but do not stop a determined person:

- There is no CAPTCHA, and the origin check does not stop scripts.
- Phone numbers are not verified, so someone can book with another person's number.
- Someone with many addresses and numbers can fill the daily cap, which then blocks real customers until the window ends.

If your host is behind a proxy or CDN, all visitors may seem to come from the same address and share one limit. Set `client_ip_header` to the header your proxy sets. Leave it empty otherwise, or visitors can fake their address.

## Personal data

**In your Google Calendar:** the customer's name, mobile number, note, service and time, the reminder link, a keyed hash of the number used for the per-number cap, and a keyed hash of the name and note used to recognise a retried request. This is the only place the app stores personal details.

**On your server, in `data/`:** lock files, rate counters keyed by a salted hash of the visitor's IP address, the salt, the Google access token, and for 10 minutes the start, end and event ID of each new booking. No names or numbers. Each file is replaced whole, so a full disk makes requests fail instead of silently resetting the limits. Your host's own web server logs are separate from this app. If you delete `data/`, the per-number cap no longer counts earlier bookings.

**In the visitor's browser:** the widget uses no cookies and no browser storage.

You are responsible for your privacy notice (link it with `privacy_url`) and for deleting old events when you no longer need them.

## Known limitations

- It has never been run against Google.
- One calendar and one booking per time. No several staff, rooms or calendars.
- Customers cannot cancel or reschedule by themselves.
- No automatic WhatsApp, SMS or email messages.
- No CAPTCHA, payments, recurring appointments or admin panel.
- Mobile numbers only from Jordan (+962), Palestine (+970), Syria (+963), Lebanon (+961), Saudi Arabia (+966), the UAE (+971), Kuwait (+965), Qatar (+974), Bahrain (+973) and Oman (+968).
- Times are shown in the business time zone, not the visitor's.
- One server only.

## Tests

```bash
npm test
```

This runs the Node.js tests and then the PHP tests, all against the local fake server. On PHP 8.2 and Node.js 24 the totals were:

```text
ℹ pass 63
ℹ fail 0
...
178 passed, 0 failed
```

The tests pass in CI on Ubuntu and Windows with Node.js 22 and 24 and PHP 8.1 and 8.4. macOS is not tested.

## Contributing

Bug reports and pull requests are welcome. Read [CONTRIBUTING.md](CONTRIBUTING.md) before you start. For security problems, follow [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).

Made by [malik7mb7](https://malik7mb7.com/en/).
