# Changelog

All notable changes to booking-widget are listed here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-11

Not yet tested against the real Google Calendar API.

### Added

- Booking widget added with one script line, in Arabic (RTL) and English.
- PHP API with Google Calendar through a service account: free/busy check, event creation, no database.
- WhatsApp click-to-chat reminder link in every event, and a message button for the customer.
- Double-booking lock, retry-safe requests, input checks, rate limits and booking caps.
- Configuration check (`bin/check.php`) and a local demo with a fake calendar (`npm run demo`).
- A time just booked stays busy for 10 minutes even if Google's free/busy answer does not show it yet.
- Config values of the wrong type are refused at start and by `bin/check.php`.
- Data files are replaced whole, so a full disk cannot reset the rate limits and the daily cap.
- The server refuses outdated time zone data that would put Amman or Damascus appointments one hour off.
- `tests/run.php` does nothing when reached over the web.
- The widget moves the focus to the field to fix, and into the widget after "Try again" or "Book another appointment".
- `arabic_months` setting: Levantine (كانون الثاني، شباط) or standard (يناير، فبراير) Arabic month names, in the widget and in the calendar event.
- `allowed_origins` entries are written as browsers send them (lower case, no default port, no final dot).
- `closed_dates` refuses dates that do not exist, such as `2027-02-31`.
- The widget calls a reply that is not JSON, such as a PHP error page, a server error, not a lost connection.
- The phone error message names no country's number format.
- All example and test phone numbers are clearly made up (`0790000xxx`).
- `keywords` in package.json.
