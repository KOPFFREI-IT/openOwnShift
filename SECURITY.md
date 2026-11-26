# Security

## Reporting a vulnerability

Please report vulnerabilities confidentially through GitHub's private vulnerability reporting: open the [Security tab of the repository](https://github.com/KOPFFREI-IT/openOwnShift/security) and choose "Report a vulnerability" (direct link: [new security advisory](https://github.com/KOPFFREI-IT/openOwnShift/security/advisories/new)). The report is visible only to you and KOPFFREI.IT. Do not report vulnerabilities in a public issue, discussion or pull request.

Helpful:

- the affected version (shown under "Was ist neu?" and in `api/config/version.php`),
- a description and the steps to reproduce it,
- the possible impact.

OwnShift is developed further without any promise of fixes or timelines. Reports are read, but there is no promised response, no promised fix and no timeline. There is no notification about new versions. Please allow time before publishing details.

Operators are responsible for the security of their own installation: keep PHP and the web server up to date, follow the [operator handbook](BETREIBERHANDBUCH.md) (German) and, if needed, fix vulnerabilities in their own copy.

There has been no independent third-party security audit. The checks so far are automated tests (including a `Security` test suite and E2E attack scenarios) and repeated code reviews with AI tools.

## Deliberate design decisions

- **Session token in the browser.** The session token is kept in the browser's storage (`sessionStorage`, with "stay signed in" `localStorage`) and is sent only in the `Authorization` header. There are no cookies and therefore no CSRF; in exchange, a script that got into the page could read the token. Against that stand the escaping of all output and a Content-Security-Policy without inline scripts and without inline styles (`script-src 'self'; style-src 'self'`). Apache sets the policy for all pages through `mod_headers` (`public/.htaccess`); without that module OwnShift sets it itself only for the main app (`public/index.php`), not for the portal, login, wall display and team link. The print views send their own, stricter policy with a nonce for their style blocks.
- **Tokens only as hashes.** All tokens (sessions, password reset, exports, calendar feed, wall display and its sessions, team link) are stored only as a SHA-256 hash and are therefore shown only once, when they are created. Whoever has a copy of the database cannot use them.
- **No secrets in server logs where avoidable.** Display and reset tokens and the team link travel in the fragment of the address (`#token=…` or `woche.html#…`) and reach the server only in the request body (the team link through `POST /team-link/view`). They do end up in the browser history and wherever the link is passed on. The calendar feed needs its token in the path, because calendar apps send no headers. Export windows (print views, calendar files) carry an export token in the address. It is valid for five minutes and can be used more than once in that time. It is bound to the export path it was requested for (for example `export/employees/2026/48`, at least `export/<type>/` for one of the export types): it opens every route that begins with that path, with the rights of the user who requested it, and no other route. A token in a URL is accepted only on export routes and only as such an export token, never as a session token.
- **The team link** is valid until it is renewed or switched off. Invalid requests are throttled per address, separately from the sign-in.
- **Display PIN.** 6 to 8 digits, accepted only from allowed addresses, with at most 10 failed attempts in 15 minutes and 30 a day per address; failed attempts are written to the audit log. The PIN itself is stored in plain text (admins see it in the settings). Where more protection is needed, use display tokens instead of the PIN.
- **Sign-in.** Failed sign-ins lock the account for a configurable time. Anyone who knows a username can trigger that lock; this is a deliberate trade-off in favor of protection against password guessing. Failed attempts are also throttled per connection address (`REMOTE_ADDR` only, never `X-Forwarded-For`); behind a reverse proxy or CDN the web server must pass on the real address (see `BETREIBERHANDBUCH.md`, section 5.5). Two-factor sign-in (TOTP) with backup codes is available for every account. Sessions expire after a configurable lifetime and optional idle time; users can see and end their sessions.
- **Files outside the web root.** Database, backups, logs and keys (`.2fa-key`, `.smtp-key`) are blocked through `.htaccess` or lie outside the web directory when the domain points at `public/`. On web servers without `.htaccess` the second is mandatory (see the README).
