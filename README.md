# openOwnShift

Shift planning for small and medium-sized businesses that runs on ordinary webhosting: PHP and SQLite, no database server, no build step. Upload it via FTP, run the setup page, plan. Updates work the same way, with an update assistant in the browser.

The application itself is called **OwnShift**; the name shown in the app is configurable. Its interface is in German and fully translatable: every visible text sits in language files (see [Adapting OwnShift](docs/customizing.md#adding-another-language)). The code is meant to be adapted to your own business with an AI coding assistant, and comes with the instructions and tests for that.

**Status:** OwnShift was originally built by KOPFFREI.IT for one customer and is published here as free software under the [AGPL-3.0](#license). It is also an exploration of how far AI-assisted development can go. Version 1.0.0 is complete and tested. Suggestions for improvement are welcome in the [Discussions](https://github.com/KOPFFREI-IT/openOwnShift/discussions); whether and when anything is implemented is not promised. There is no support and there are no promised bug fixes. Anyone may use it and adapt it to their own business, preferably with an AI coding assistant, following [AGENTS.md](AGENTS.md) and [docs/customizing.md](docs/customizing.md). It was mostly written with an AI coding tool (see [How it was made](#how-it-was-made)) and comes without warranty. Please read the [known limitations](#known-limitations) before you use it.

We would like OwnShift to keep developing, to be used and to help someone. If you would like to work on it together with KOPFFREI.IT and help maintain it, please get in touch through [kopffrei.it](https://kopffrei.it). Forks and your own further development are explicitly welcome.

![Weekly planning with areas, shifts and assignments](docs/screenshots/planning.png)

## Features

- **Planning** by calendar week with areas (e.g. till, warehouse), shifts with breaks and variants, required staff and shift lead per shift, an auto-planner, week releases for the team
- **Checks** when assigning: absences, contractual work days, availability rules, rest periods, overlaps (also across midnight), public holidays, qualifications; hard rules can be overridden only as a logged exception
- **Templates:** save and apply weeks, generate recurring shifts, copy shifts from other weeks or days
- **Leave and absences:** requests with approval, allowances with carry-over and expiry, company holidays, leave blackouts, special leave, configurable absence types
- **Hours:** target and planned hours per week and month, public holidays by German state, part time
- **Employee portal:** own shifts, team schedule, leave requests, calendar feed (ICS), announcements and events, two-factor sign-in
- **Wall display** for a screen in the workplace, opened with a display token or a PIN from allowed addresses
- **Roles:** admin, planner, area manager (only their areas), leave manager, employee
- **Exports:** print views of the week (PDF through the browser's print dialog), calendar files (ICS), CSV for the audit log and data cleanup; a read-only week link for the team
- **Operations:** audit log, data cleanup with retention periods, backups, setup wizard, simple mode that hides everything beyond plain planning

| Employee portal | Leave management |
|---|---|
| ![Employee portal with the week's shifts](docs/screenshots/portal.png) | ![Leave requests with team overview](docs/screenshots/leave.png) |

| Wall display | Settings | Portal on a phone |
|---|---|---|
| ![Wall display with the week schedule](docs/screenshots/display.png) | ![Working time rules in the settings](docs/screenshots/settings.png) | ![Employee portal on a phone](docs/screenshots/portal-mobile.png) |

The screenshots show made-up test data (`node tools/screenshots.mjs` regenerates them).

## Requirements

- PHP 8.3 or newer with `pdo_sqlite`, `openssl` and `mbstring`. Some features also need `fileinfo` (logo upload), `zip` (calendar files of all employees as one ZIP) and `allow_url_fopen` with outgoing HTTPS (importing public holidays from feiertage-api.de). CI tests PHP 8.3 and 8.5 (PHPStan and PHPUnit on both, the browser tests on 8.5); development and the full test suite run locally on PHP 8.5.
- SQLite 3.24 or newer with JSON functions (common in PHP builds; `setup.php` checks it). From 3.27 on, backups are a consistent snapshot even while requests are running.
- Apache with `mod_rewrite`, `mod_headers` and `.htaccess` files allowed. Other web servers (nginx, Caddy) ignore `.htaccess`: there the domain must point to `public/`, otherwise the database, backups and keys can be downloaded. OwnShift warns admins after sign-in when a probe file in the data directory is reachable; test it yourself anyway (opening `…/data/dienstplan.db` in the browser must fail).
- Write access for PHP to `data/` and `logs/`.

## Quick start

Installation takes about five minutes once you have the package.

1. **Build the package** (needs a shell with `bash`): `./tools/build-dist.sh "first install"` creates an update package and a fresh-install package (suffix `-fresh-install`) in `05-dist/`. Both contain the operator handbook and the user handbook (German) in `docs/`; this README is not part of the package. No ready-made packages are published.
2. **Upload** the content of the fresh-install package via FTP into a directory on your webspace. If your host allows it, point the (sub)domain at its subdirectory `public/`: then database, logs and code stay outside the web root. If not, point the domain at the main directory; the `.htaccess` there redirects into `public/` and blocks everything else.
3. **Run the setup right away:** open `https://example.org/your-path/setup.php` and create the first admin. Until you do, anyone who knows the address could do it. The database is created from the migrations.
4. `setup.php` deletes itself afterwards. If the page says that failed, delete the file by hand.
5. Sign in. The **setup wizard** (System, the gear icon at the right of the menu bar → Erste Schritte → Assistent starten) walks you through the business name, public holidays, areas and employees.

Data protection, retention, backup and restore are described in the [operator handbook](BETREIBERHANDBUCH.md) (German), the daily use in the [user handbook](03-docs/HANDBUCH.md) (German).

## Updates

1. Upload the update package (without `-fresh-install`) and overwrite the existing files, the file `api/config/version.php` last. `data/` stays untouched. Open pages notice the update by that file and offer to reload; the wall display reloads by itself.
2. At the next sign-in OwnShift detects pending database changes and sends admins to the update assistant, which first downloads a backup and keeps another one in `data/backups/`.

Until the update has run, the API answers no business requests and employees see a maintenance notice. Versions may be skipped. What changed is listed in `api/config/version.php` and, after the update, under "Was ist neu?".

## Adapting it with AI

OwnShift is built to be changed: new fields, your own rules, your own terms, exports, another language. [docs/customizing.md](docs/customizing.md) explains the structure in one page, the conventions and how the tests protect you, with step-by-step examples. [AGENTS.md](AGENTS.md) holds the binding rules for AI coding assistants; Claude Code reads it through `CLAUDE.md`.

## Development and tests

```bash
composer install && npm ci && npx playwright install chromium

php 99-tests/E2E/testdaten.php /tmp/ownshift.db                       # sample business and logins
DIENSTPLAN_TEST_DB=/tmp/ownshift.db php -S localhost:8080 -t public   # sign in: playwright_admin / playwright123
./run-tests.sh                        # PHPStan, PHPUnit, ESLint, knip, import check, Playwright
```

The tests cover business rules and permissions (PHPUnit against an in-memory database), and the app in a real browser (Playwright), including the Content-Security-Policy and an accessibility check with axe-core. The API response shape is described in [docs/api.md](docs/api.md), database migrations in [migrations/README.md](migrations/README.md).

## Security

Please report vulnerabilities confidentially as described in [SECURITY.md](SECURITY.md), which also explains the deliberate design decisions (tokens, sessions, Content-Security-Policy). There has been no independent third-party security audit.

## How it was made

OwnShift was written mostly with Claude Code (Anthropic): code, tests and documentation.

What comes from KOPFFREI.IT: the requirements from real operations, the structure, the business decisions, the review of the results and the release of every version.

How it is checked: automated tests (PHPUnit, Playwright), static analysis and repeated code reviews, also done with AI tools.

## Known limitations

- **Leave and data cleanup:** deleted leave stays in the account as taken, split into days before and after the carry-over expiry as it was at the time of the cleanup. Moving this year's expiry date by hand afterwards does not change that split.
- **Regional public holidays:** movable ones (e.g. Corpus Christi, Day of Prayer and Repentance) come in only through the yearly import. If the configured state has no entry of its own for the current or next year, the holiday list says so; it does not check that every single holiday exists.
- **Shift templates, "skip existing":** when in doubt a shift counts as existing. Two templates with the same name and times therefore create only one shift.
- **Session token in the browser:** the token is kept in the browser's storage, not in a cookie (see [SECURITY.md](SECURITY.md)).
- **Display PIN:** 6 to 8 digits, valid only from allowed addresses, counted per address (behind a shared internet connection for everyone together); after 30 wrong entries a day it is blocked for that address for up to 24 hours. Display tokens are the safer choice.
- **Audit log:** records sign-ins, users, settings, leave and absences, but not every single planning change. Actions on whole weeks (deleting shifts when copying or applying a week template, releases, exports by managing roles, calendar mails to everyone) are logged as one entry with counts, without names.
- **API:** built for the app's own interface, not a stable public API.
- **Naming:** code, routes, tables and JSON fields are English. Still German, on purpose or not yet renamed: file and directory names of the frontend, CSS classes, DOM ids, the values of `data-action` attributes (internal keys such as `bearbeiten`), many test names, the database file `data/dienstplan.db` with its environment variable `DIENSTPLAN_TEST_DB`, `public/texte.php` (serves the language files), the console output of `tools/demo-daten-supermarkt.js` and of `99-tests/migrate-test-db.sh`, and the handbooks. The full list is in [AGENTS.md](AGENTS.md#purpose-and-stack).
- **Tested environment:** Apache and the PHP built-in server, PHP 8.3 and 8.5 (CI; 8.5 also in local development), Chromium. Other browsers and web servers are not tested systematically.
- **Accessibility:** pages and the main dialogs pass an automated WCAG 2.1 A/AA check (axe-core); there has been no test with assistive technology.
- **German law built in:** public holidays by German state, working-time defaults after the German Working Hours Act. The checks are hints for planning, not legal advice.

## Support and contributions

OwnShift comes without support and there is no issue tracker. Suggestions for improvement are welcome in the [Discussions](https://github.com/KOPFFREI-IT/openOwnShift/discussions), without any promise whether or when they are implemented. Unsolicited pull requests are currently not handled; if you would like to work on it or help maintain it, get in touch first (see [CONTRIBUTING.md](CONTRIBUTING.md)). Forks are welcome.

## License

Copyright (C) 2025–2026 KOPFFREI.IT

openOwnShift is free software under the [GNU Affero General Public License, version 3](https://www.gnu.org/licenses/agpl-3.0.html) (only this version, `AGPL-3.0-only`; text in [LICENSE](LICENSE)). In short, and without replacing the license text, which alone is binding:

- You may use, study, change and pass it on for any purpose, also commercially, and host it for yourself or for others.
- Whoever passes on a copy, changed or not, must pass it on under the AGPL-3.0 together with its source code.
- Whoever changes OwnShift and lets others use the changed version over a network must offer those users its source code (section 13). The app has a source link for this (System → Branding → Adresse des Quelltexts); by default it points to this repository, so enter the address of your changed version there.
- The software comes without any warranty; details are in the license.

For uses the AGPL-3.0 does not permit, you can ask KOPFFREI.IT about a different license through [kopffrei.it](https://kopffrei.it).

Outside the license, as a request and trademark note: the name "OwnShift" and the note "by KOPFFREI.IT" are not licensed to you. Please mark changed versions as changed and do not present them as an offer of KOPFFREI.IT.

Bundled components of other authors:

- [PHPMailer](https://github.com/PHPMailer/PHPMailer) 7.2.0 (unchanged), LGPL 2.1, text in `lib/PHPMailer/LICENSE`
- [flatpickr](https://github.com/flatpickr/flatpickr) 4.6.13, MIT, text in `public/js/lib/LICENSE-flatpickr.txt`
- [QRCode.js](https://github.com/davidshimjs/qrcodejs), MIT, contains "QRCode for JavaScript" by Kazuhiko Arase (MIT); text in `public/js/lib/LICENSE-qrcodejs.txt`. The library is no longer maintained by its author; it runs only in the browser and draws the QR codes for the two-factor setup and the team link (as SVG).
- Some icons from [Feather](https://github.com/feathericons/feather), MIT, text in `public/js/lib/LICENSE-feather.txt`

The TOTP class in `lib/TOTP/` is part of OwnShift. The libraries are files in the repository (no package manager at runtime) and are updated by hand with a new version. Composer and npm are needed only for tests and checks.
