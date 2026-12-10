# Security policy

## Supported versions

Only the latest release receives security fixes.

## Report a vulnerability

Please do **not** open a public issue for a security problem.

Use GitHub's private reporting instead: open the **Security** tab of this repository and choose **Report a vulnerability**. If you do not see that button, open an issue that asks for a private contact, without any details of the problem. Include in your report:

- what the problem is and where it is,
- the steps to reproduce it,
- what an attacker could do with it.

## What to expect

- We confirm that we received your report within 3 working days.
- We share our assessment and a plan within 10 working days.
- We credit you in the release notes when the fix ships, unless you prefer to stay anonymous.

## What the server protects, and what it does not

- The service account key, the access token and the config file must stay outside the web root. The server refuses to start when the key or the data folder is inside the public folder.
- The origin allow list stops other websites from using the API through a visitor's browser. It does not stop scripts. Rate limits and booking caps reduce abuse; there is no CAPTCHA.
- Names and notes that look like web or IP addresses are refused, because calendars turn them into links. This is a filter, not a guarantee: treat visitor text in your calendar with care.
- The double-booking lock works on one server with a local disk. It does not work across several servers.
