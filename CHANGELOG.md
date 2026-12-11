# Changelog

All notable changes to booking-widget are listed here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- Booking widget added with one script line, in Arabic (RTL) and English.
- PHP API with Google Calendar through a service account: free/busy check, event creation, no database.
- WhatsApp click-to-chat reminder link in every event, and a message button for the customer.
- Double-booking lock, retry-safe requests, input checks, rate limits and booking caps.
- Configuration check (`bin/check.php`) and a local demo with a fake calendar (`npm run demo`).
- Not yet tested against the real Google Calendar API.

### Fixed

- A time just booked stays busy for 10 minutes even if Google's free/busy answer does not show it yet.
- Config values of the wrong type are refused at start and by `bin/check.php`, instead of breaking every request.
- Data files are replaced whole, so a full disk can no longer reset the rate limits and the daily cap.
- The server refuses outdated time zone data that would put Amman or Damascus appointments one hour off.
- `tests/run.php` does nothing when reached over the web.
- The widget moves the focus to the field to fix, and into the widget after "Try again" or "Book another appointment".
