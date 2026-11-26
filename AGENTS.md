# AGENTS.md

Rules for AI coding assistants (and people) working on this repository. They are binding: follow them unless the person you work for explicitly decides otherwise. A longer walkthrough with worked examples is in [docs/customizing.md](docs/customizing.md).

## Purpose and stack

OwnShift is a shift-planning web app (weekly schedules, leave, absences, employee portal, wall display) for small and medium-sized businesses. It runs on ordinary shared webhosting:

- PHP 8.3+ with SQLite (PDO), no framework, no database server
- vanilla JavaScript (ES modules), no bundler, no build step
- deployment by uploading a package via FTP; database updates run from a web assistant

Code, identifiers, comments, routes, tables and JSON fields are English. The user interface is German, but every visible text comes from the language files (see "Texts"). German on purpose, or kept from before and renamed only as a change of its own:

- the user handbook (`03-docs/HANDBUCH.md`), the operator handbook (`BETREIBERHANDBUCH.md`) and the changelog in `api/config/version.php`;
- file, directory, CSS class and DOM id names in the frontend (see "Frontend"), and the values of `data-action` attributes (internal keys such as `bearbeiten`, `loeschen`);
- many test names and test helpers (see "Tests");
- the database file `data/dienstplan.db` and the environment variable `DIENSTPLAN_TEST_DB` (renaming them would break existing installations and setups);
- `public/texte.php`, the endpoint that serves the language files to the browser;
- the demo data and console output of `tools/demo-daten-supermarkt.js`, and the output of `99-tests/migrate-test-db.sh`;
- data stored in the database: seed rows of `001_schema.sql` (absence types, public holidays) and placeholder names of deleted or anonymized employees.

## Commands

```bash
composer install && npm ci            # dev tools only; the app has no runtime dependencies

composer test                         # PHPUnit, all suites (in-memory SQLite)
./vendor/bin/phpunit --testsuite Integration
./vendor/bin/phpunit --filter testName
composer analyse                      # PHPStan level 5
npm run lint                          # ESLint (public/, 99-tests/E2E/) and the named-import check
npx knip                              # unused files and exports
npx playwright test                   # E2E; starts its own server on port 3334 (E2E_PORT to change)
npx playwright test 99-tests/E2E/urlaub.spec.js
./run-tests.sh                        # everything: PHPStan, PHPUnit, ESLint, knip, import check, Playwright

./tools/build-dist.sh "Description"   # update and fresh-install packages in 05-dist/
node tools/screenshots.mjs            # regenerate docs/screenshots/ from the test data
```

Local dev server with sample data (logins `playwright_admin`, `playwright_planer`, `playwright_urlaubsverwalter`, `playwright_user`, password `playwright123`):

```bash
php 99-tests/E2E/testdaten.php /tmp/ownshift.db
DIENSTPLAN_TEST_DB=/tmp/ownshift.db php -S localhost:8080 -t public
```

Without `DIENSTPLAN_TEST_DB` the app uses `data/dienstplan.db`.

## Architecture

### Request path

```
browser ── public/api.php ── api/index.php
                              ├─ api/bootstrap.php   headers, autoloader, PDO (WAL, foreign keys), Registry
                              ├─ 503 update_required while migrations are pending
                              └─ Router ── AuthMiddleware ── XyzController::action()
                                                              ├─ Input / AreaScope / Settings
                                                              ├─ api/services/*  (business rules)
                                                              └─ returns ApiResponse → Router sends it
```

- The root `.htaccess` rewrites everything into `public/`, the only web-exposed directory. `api/`, `data/`, `logs/`, `exports/`, `lib/`, `migrations/` are not reachable from the web.
- **Routes** are all in `api/index.php` (`$router->get('/areas', 'AreasController', 'list', ['AuthMiddleware'])`). Specific routes go before parameterized ones (`/shifts/variant` before `/shifts/{id}`).
- **Controllers** (`api/controllers/*Controller.php`) extend `api/core/BaseController.php`, which only holds controller basics: `body()` and `query()` (typed `Input`), `week()`, `ok()`, `fail()`, `transaction()`, `requireAuth()`, `requireRole()` with the role groups (`ADMIN`, `PLANNER_ROLES`, `SCHEDULING_ROLES`, `LEAVE_ALLOWANCE_ROLES`, `MANAGING_ROLES`), `scope()`, `checked()`, `auditLog()`, `saveSettings()`.
- **Responses:** actions return an `ApiResponse` (`api/core/ApiResponse.php`); they never `echo` or `exit`. `fail()` and the access checks throw an `ApiError` that the router turns into the error response.
- **Area access** goes through `api/core/AreaScope.php` (`$this->scope($user)`): an area manager only reaches the areas assigned to them. Use `requireEmployee()`, `requireShift()`, `requireArea()`, `areaSql()`, `employeeSql()`, `ownEmployeeId()`.
- **Business rules** live in `api/services/`. Services get PDO (and the user, if needed) as parameters, never from the `Registry`. They throw `InvalidArgumentException` or `RuleConflict` (`api/core/RuleConflict.php`) with a text from the language files; the controller wraps the call in `$this->checked(fn() => …)` to turn them into 400/409.
- Also in `api/core/`: `Auth.php` (sessions, passwords, 2FA state, `tokenHash()`), `MigrationManager.php`, `Router.php`, `ErrorHandler.php` (unhandled errors → 500 with `error_id`, logged to `logs/api-errors.log`), `SqliteConnection.php`.
- `lib/` holds vendored PHPMailer and the own TOTP class (no Composer at runtime). `exports/` holds the print-view templates. `tools/setup.php` is the first-install wizard; the fresh-install package copies it into `public/`.

### Response shape

Success: `{ "data": … }`. Error: `{ "error": { "code": "not_found", "message": "…" } }`, extra fields inside `error` only when the caller needs them. Fixed codes per status (`invalid_input`, `unauthenticated`, `forbidden`, `not_found`, `conflict`, …); own codes only where the caller must tell cases apart, for example `exception_possible` (409, an assignment that is possible only as an explicit exception) or `update_required` (503). The frontend tells errors apart by `code`, never by `message`.

### Database

- SQLite at `data/dienstplan.db`. The schema comes only from `migrations/` (see [migrations/README.md](migrations/README.md)); `001_schema.sql` is the complete first schema with its seed data.
- All settings are rows in the table `settings` (section, key, value), read and written only through `api/services/Settings.php`. `Settings::SCHEMA` holds each key's validation rule and default.
- Who works when: table `assignments`, team with `as_lead = 0`, shift lead with `as_lead = 1`. Weekdays are ISO numbers, 1 = Monday to 7 = Sunday. Week numbers are ISO weeks with their ISO year.
- Tokens (sessions, exports, password reset, calendar feed, display, team link) are stored only as `Auth::tokenHash()` (SHA-256).

### Frontend

- Pages: `public/index.php` (main app for the managing roles; it includes the parts in `public/html/partials/`), `public/employee.html` (employee portal), `public/display.html` (wall display), `public/woche.html` (read-only week link for the team), `public/login.html` and the password pages, `public/update.html` (update assistant).
- Scripts under `public/js/`: `core/` (API client `api.js`, state, `i18n.js`, helpers), `modules/<feature>/` (one directory per tab), `ui/` (shared dialogs and modals), `portal/`, `display/`, `seiten/` (login and password pages), `services/`, `lib/` (vendored). `public/app.js` and `public/auth.js` are the entry points of the main app.
- **Naming rule:** every new name is English: identifiers in PHP and JavaScript, and also new files and directories, DOM ids, CSS classes, `data-` attributes and test names. Existing German file, directory, id and class names stay as they are; rename them only as a deliberate change of its own (with all references, tests and `tools/build-dist.sh`), never in passing.
- File, directory, CSS class and DOM id names in the frontend are still German. Main ones: `smartshifts` = planning, `mitarbeiter` = employees, `bereiche` = areas, `abwesenheiten` = absences, `urlaub-admin` / `urlaub-employee` = leave management / leave in the portal, `vorlagen` = templates, `regeln` = availability rules, `kommunikation` = announcements and notes, `berichte` = reports, `feiertage` = public holidays, `kalender` = calendar feed, `einrichtung` = setup wizard, `config` = settings tab, `qualifikationen` = qualifications.
- **Buttons in lists and dialogs** are dispatched by one delegated listener: the element carries `data-action="…"` (plus the ids it needs, an employee always as `data-employee-id`), the listener finds it with `closest('[data-action]')` and calls the entry of its action map (`ACTIONS[button.dataset.action]`). Use this for new buttons instead of one listener per button. The values of existing actions are German internal keys (`bearbeiten`, `loeschen`, `schliessen`, …) and stay as they are; new actions get English values. `99-tests/Unit/DataAttributeNamesTest.php` keeps the attribute names from drifting.
- CSS: global rules in `public/style.css`, per feature in `public/css/modules/`, shared components in `public/css/components/` (`utilities.css`, `dialoge.css`), stand-alone pages in `public/css/pages/`.

## Hard rules

1. **Schema only through migrations.** Never create or change tables or columns at runtime. A schema change is a new migration file (`.sql`, or `.php` for data corrections). Never edit a migration that has been released, `001_schema.sql` included.
   - **Adapting an installation** (your own fields, types, seed data): `migrations/local/local_NNN_description.sql`, numbered on its own from `001`. Local migrations run after the core ones and are stored as `local/NNN`, so they never collide with migrations of later OwnShift versions. This is the default for everything done with this guide.
   - **Changing OwnShift itself** (a contribution upstream): `migrations/NNN_description.sql` with the next free core number.
2. **Settings only through `Settings::SCHEMA`.** A new setting is a new key with rule and default in the schema (no migration needed); controllers save with `saveSettings()`, always with the list of keys that endpoint may write. A new key in the section `general` also needs its endpoint: either add it to `SettingsController::GENERAL_KEYS` (read by area managers and written by admins through `GET`/`PUT /settings/general`) or give it its own endpoint; `ConfigValidationTest::testEveryGeneralKeyHasAnOwner` fails until you decide.
3. **Every route checks sign-in and role.** Add `['AuthMiddleware']` and call `requireAuth()` plus `requireRole()` (or an explicit role check) in the action; area-bound data also through `AreaScope`. A route without `AuthMiddleware` must be added to the public list in `99-tests/Security/RoutenTest.php` with a reason; that test also checks that every route's controller method exists and no route hides another.
4. **One response shape.** Return `$this->ok($data)`; report errors with `$this->fail($message, $status, $code)`. Files go through `ApiResponse::content()` or `ApiResponse::file()`. New error codes are documented where the caller reads them.
5. **Input only through `Input`.** Read the body and the query with `$this->body()->string('name')`, `->int()`, `->bool()`, `->date()`, `->list()`, `->stringList()`, `->intList()`, `->object()`; a wrong type ends with 400 `invalid_input` and the field name. Week and year through `$this->week()`. Never read `$_GET`, `$_POST` or `php://input` in a controller.
6. **Texts only from the language files.** Server: `t('domain.key', ['name' => $value])` with the texts in `api/lang/de/<domain>.php`. Browser: `t()` / `tHtml()` from `public/js/core/i18n.js` (texts from `api/lang/de/ui_*.php`, served by `public/texte.php`); in PHP-rendered parts `<?= t_html('…') ?>`; in static HTML `data-i18n="…"` (plus `data-i18n-placeholder`, `-title`, `-aria-label`, `-alt`). Write keys out in full (no keys built at runtime): `99-tests/Unit/SprachdateiTest.php` checks that every used key exists and every text is used.
7. **No inline scripts, no inline styles.** The Content-Security-Policy allows neither (`script-src 'self'; style-src 'self'`). Styles go into a CSS class; a value that cannot be a class (area color, bar width, timeline position) goes into a `data-style-<property>` attribute that `public/js/core/data-styles.js` applies (only the properties listed there). Show and hide with the `hidden` attribute, not with `style.display`. No `on…=` handler attributes. The E2E spec `csp.spec.js` reports every violation.
8. **Escape all output.** In JavaScript markup use `escapeHtml()` (`public/js/core/escape.js`), `escapeAttr()` (`public/js/core/utils.js`) or `tHtml()`; in PHP `htmlspecialchars()`, `t_html()` or `ExportHtml::e()`.
9. **Messages and questions through the shared helpers.** `showAlert()`, `showConfirm()`, `showPrompt()` from `public/js/ui/dialogs.js` (ESLint forbids `alert`, `confirm`, `prompt`); own dialogs use `public/js/ui/modale.js` for role, focus and Escape. Form fields need a `<label for>` or `aria-label`; `zugaenglichkeit.spec.js` checks pages and dialogs with axe-core.
10. **Tests first.** Write or adjust the test that shows the change (PHPUnit for rules and API, Playwright for flows) before changing the code, and run `./run-tests.sh` before you call the work done. Tests build their database from the full migration chain and must not create tables themselves.
11. **Independent review after larger changes.** After a change of more than a few lines in business rules, access checks or migrations, ask for a second, independent review of the diff (another session or another person, with the task "find bugs and regressions"), fix what it finds and repeat until a round finds nothing of medium severity.
12. **Release:** update `APP_VERSION` and `APP_CHANGELOG` in `api/config/version.php` together. A new file directly in `public/` or a new top-level directory must be added to `tools/build-dist.sh`, which lists them one by one.

## Do not touch without understanding it

Changes here can lock people out, leak data or corrupt leave accounts. Read the code and its tests first, and keep the existing tests green.

- **Sign-in, sessions and tokens:** `api/core/Auth.php`, `api/middleware/AuthMiddleware.php`, `api/services/TwoFactorService.php`, `public/auth.js`. Session tokens travel only in the `Authorization` header; tokens are stored only as hashes; a token in a URL is accepted only on export routes and only as a short-lived export token.
- **Role and area checks:** the role groups in `BaseController`, `AreaScope`, `AccountService` (the last admin, shared e-mail addresses), `MessageVisibility`. Hiding a button (`data-rollen`) is not a permission check; the server must check every action itself.
- **Migration mechanics:** `api/core/MigrationManager.php`, the list of routes reachable during an update in `api/index.php`, `public/update.html`. Code on the login path must work with the schema of the version being updated from.
- **Leave accounts:** `api/services/LeaveAllowanceService.php`, `api/services/LeaveRules.php`, `api/services/CompanyHolidayService.php`, the leave controllers. Carry-over is derived from the previous year, not stored; `leave_rules` keeps the rules of closed years; data cleanup and company holidays must leave the remaining accounts unchanged. The tests in `99-tests/Integration/` around leave (`Kontingent…`, `Urlaub…`, `Betriebsferien…`, `DataCleanupTest`) describe the expected numbers.

## Tests

- PHPUnit suites `Unit`, `Integration`, `Concurrency`, `Security` (`phpunit.xml`), bootstrapped by `99-tests/bootstrap.php` against in-memory SQLite. Controller tests call the action directly and read the returned `ApiResponse` (`TestCase::antwort()`, input via the trait `Tests\Support\EingabeSetzen`). `ohneFeiertage()` in `TestCase` removes the seeded public holidays.
- Playwright specs in `99-tests/E2E/` run in parallel against one server with the data from `testdaten.php`; tests inside a file run in order. Each spec plans on its own day so specs do not interfere. Helpers in `helpers.js` fail loudly.
- Both setups set `OWNSHIFT_DB_STRICT=1`, which reports code that keeps reading a statement it had to close before a write.
- Test names and test helpers are still partly German; new tests and helpers get English names (see the naming rule under Frontend).
- Do not assert fixed counts of the seed data (for example "there are 4 absence types" or "16 public holidays"): an installation or a later migration may add or remove seed rows. Create the data the test needs and count only that, or compare before and after.
