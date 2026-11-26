# Adapting OwnShift with an AI assistant

OwnShift is meant to be adapted to your business: your terms, your rules, the fields you need. You do not have to be a developer to do that, but you will work with a coding assistant (Claude Code, Codex, Cursor or similar) on a copy of the code. This guide gives you and the assistant what you need for that: how the app is built, the conventions it must keep, how the tests protect you, and worked examples with the files involved.

The assistant reads [AGENTS.md](../AGENTS.md) on its own (Claude Code through `CLAUDE.md`, which imports it). Point it at this guide as well when you start a larger change.

## Before you start

- Work on a copy, in Git, never directly on the server. Install the dev tools once: `composer install && npm ci`, then `npx playwright install chromium`.
- Start a local server with sample data and try your change in the browser:

  ```bash
  php 99-tests/E2E/testdaten.php /tmp/ownshift.db
  DIENSTPLAN_TEST_DB=/tmp/ownshift.db php -S localhost:8080 -t public
  ```

  Sign in as `playwright_admin` (or `playwright_planer`, `playwright_urlaubsverwalter`, `playwright_user`), password `playwright123`.
- Run `./run-tests.sh` before and after every change. If it was green before and is red after, the change broke something.
- Deploy the result like a regular update: build the package with `./tools/build-dist.sh "my change"` and upload it (see the [README](../README.md#updates)).

A good request to the assistant names the goal, the people it affects and how you will check it, for example: "Employees need a phone number. Planners and admins can edit it, area managers can see it. It must not appear on the wall display. Write the tests first, then the change, then run ./run-tests.sh."

## How the app is built

```mermaid
flowchart LR
    subgraph Browser
        UI["index.php, employee.html,<br/>display.html, woche.html"]
        JS["public/js/core/api.js"]
    end
    subgraph Server["Server (PHP)"]
        R["api/index.php<br/>routes"]
        M["AuthMiddleware"]
        C["api/controllers/*Controller"]
        S["api/services/*"]
        L["api/lang/de/*.php"]
    end
    DB[("SQLite<br/>data/dienstplan.db")]
    MIG["migrations/*.sql,<br/>migrations/local/*.sql"]

    UI --> JS -->|"JSON { data } / { error }"| R --> M --> C --> S --> DB
    C --> L
    MIG -->|"schema"| DB
    L -->|"public/texte.php"| UI
```

1. The browser calls `api.php/<route>` through `public/js/core/api.js`. Requests carry the session token in the `Authorization` header.
2. `api/index.php` lists every route and the controller method that handles it. `AuthMiddleware` checks the session first.
3. The controller (`api/controllers/`) checks the role (`requireRole()`), the area access (`$this->scope($user)`) and the input (`$this->body()`, `$this->query()`), calls the services and returns `$this->ok($data)` or ends with `$this->fail($message, $status)`.
4. Services (`api/services/`) hold the business rules: assignment checks, leave accounts, exports, mail.
5. The schema comes only from `migrations/`; settings from `Settings::SCHEMA` in `api/services/Settings.php`.
6. Every visible text is in `api/lang/de/`. Server code uses `t('domain.key')`; the browser gets the same texts through `public/texte.php` and uses `t()` from `public/js/core/i18n.js`.

The frontend has one directory per tab in `public/js/modules/` and one HTML part per tab in `public/html/partials/tabs/`. Their names are German (`mitarbeiter` = employees, `smartshifts` = planning, `urlaub-admin` = leave management, …; the full list is in [AGENTS.md](../AGENTS.md#frontend)).

## Conventions the assistant must keep

These are the hard rules from [AGENTS.md](../AGENTS.md#hard-rules), in short:

- **Schema only through new migrations**, never by editing a released one (`001_schema.sql` included) and never at runtime. Your own migrations go into `migrations/local/` (`local_001_….sql`, `local_002_…`), so they never collide with migrations of later OwnShift versions ([migrations/README.md](../migrations/README.md#adding-a-migration)).
- **Settings only through `Settings::SCHEMA`**: a new key with rule and default, no migration. To make it editable, an endpoint must also allow it: for a key in `general`, add it to `SettingsController::GENERAL_KEYS` (then `GET`/`PUT /settings/general` read and write it; area managers can read it) or give it an own endpoint. `ConfigValidationTest::testEveryGeneralKeyHasAnOwner` fails until the key has one of the two.
- **Every route signs in and checks the role**; area-bound data through `AreaScope`. Public routes must be listed in `99-tests/Security/RoutenTest.php`.
- **One response shape**: `{ data }` or `{ error: { code, message } }` ([docs/api.md](api.md)).
- **Input only through `Input`** (`$this->body()->string('name')` …), never `$_GET`/`$_POST`.
- **Texts only from the language files**, keys written out in full.
- **No inline scripts or styles** (the Content-Security-Policy blocks them); dynamic values through `data-style-*`, visibility through `hidden`.
- **Escape all output**; messages through `public/js/ui/dialogs.js`.
- **Tests first**, and an independent review after larger changes.

## Tests as your safety net

| Command | What it checks |
|---|---|
| `composer test` | PHPUnit: business rules (`Unit`, `Integration`), parallel requests (`Concurrency`), permissions and attacks (`Security`) |
| `composer analyse` | PHPStan: type errors, unknown methods |
| `npm run lint` | ESLint and that every JS import exists |
| `npx knip` | unused files and exports |
| `npx playwright test` | the app in a real browser: planning, leave, portal, display, exports, the Content-Security-Policy, accessibility (axe-core) |
| `./run-tests.sh` | all of the above |

Ways of working that pay off:

- **Test first, then change.** Ask the assistant to write a test that fails without the change and passes with it. A change without a test is a change nobody can check later.
- **Never weaken a test to make it pass.** If an existing test fails, find out why. Only change it when the behavior it describes is supposed to change, and say so.
- **Ask for a second review** after every larger change: a new session (or another tool) gets the diff with the task "find bugs and regressions, with evidence". Fix what it finds and repeat until a round finds nothing of medium severity. Fresh changes almost always contain a mistake the author does not see.
- **Check the result in the browser** with the sample data, in the role that uses it.

## Examples

Each example lists the files involved. File and function names are the ones in the code; line numbers are left out on purpose, because they change.

### A new absence type

Most absence types need no code at all: **Urlaub → Einstellungen → Beantragbare Abwesenheitstypen** (leave management, settings) creates a type with name, color and its flags (requestable by employees, with allowance, half days, lead time, approval, substitute, limits per area and in total). `AbsenceTypesController::create` derives the id from the name (`AbsenceTypes::idFromName`).

If every new installation should have the type, add it as a seed row in a new migration:

1. `migrations/local/local_001_absence_type_sabbatical.sql` (the next free local number; the examples in this guide and in [migrations/README.md](../migrations/README.md) count on from here):

   ```sql
   -- @description: Absence type "Sabbatical"
   INSERT OR IGNORE INTO absence_types (id, name, color, requestable_by_employee, has_allowance,
       half_days_allowed, lead_time_days, requires_approval, requires_substitute)
   VALUES ('sabbatical', 'Sabbatical', '#0ea5e9', 1, 0, 0, 30, 1, 0);
   ```

2. Test: `99-tests/Integration/AbwesenheitstypAnlegenTest.php` shows how the types are tested; a short test that the seeded type exists and can be requested is enough.

Only a type with its own behavior needs code. The built-in ones show where that lives: `vacation` (leave account, blackouts, carry-over) is referenced by id in `LeaveController`, `LeaveAdminController`, `LeaveAllowancesController` and `LeaveAllowanceService`; `vacation`, `special_leave` and `company_holiday` are protected from deletion in `AbsenceTypesController` (`PROTECTED_TYPES`).

Mind privacy: with **System → Display → Abwesende anzeigen → Mit Abwesenheitstyp** the wall display shows the type of an absence to everyone in the room (the default shows names only). A neutral name ("Abwesend" instead of "Krank") keeps health data off the screen; on health data as absence types see `BETREIBERHANDBUCH.md`, section 6.1.

### An additional field on the employee

Example: a phone number. The employee master data runs through one function, `EmployeesController::masterDataFromInput()`, which both `create()` and `update()` use; `list()` returns all columns. So the backend change is small.

1. **Migration** `migrations/local/local_002_employee_phone.sql` (next free local number):

   ```sql
   -- @description: Phone number for employees
   ALTER TABLE employees ADD COLUMN phone TEXT;
   ```

2. **Input and validation** in `api/controllers/EmployeesController.php`, `masterDataFromInput()`:

   ```php
   $phone = trim($e->string('phone'));
   if (mb_strlen($phone) > 30) {
       $this->fail(t('employees.phone_invalid'), 400);
   }
   // … in the returned array:
   'phone' => $phone ?: null,
   ```

   `create()` and `update()` write every key of this array, and `changesForAudit()` logs the change. `update()` replaces the master data as a whole: a field missing from a `PUT /employees/{id}` is reset to its default, not kept (see [docs/api.md](api.md#input)). The employee dialog always sends every field, so the new field must be part of the `employee` object in `speichern.js` (step 5); other callers of the route must send it too.
3. **Privacy:** add `phone = NULL` to the `UPDATE employees SET …` in `anonymize()`. Decide whether area managers may change it (`limitAreaManagerChanges()` keeps fields they must not change). Add the field to the list of personal data in `BETREIBERHANDBUCH.md`, section 1.2.
4. **Texts:** `'phone_invalid'` in `api/lang/de/employees.php`; `'phone_label'` (and a hint if needed) in `api/lang/de/ui_employees.php`.
5. **Frontend:**
   - `public/html/partials/components/modal-mitarbeiter.html`: a `form-group` with `<label for="input-phone"><?= t_html('ui_employees.phone_label') ?></label>` and `<input type="tel" id="input-phone" maxlength="30">`, next to the e-mail field.
   - `public/js/modules/mitarbeiter/dialog.js`, `fillForEdit()`: `field('input-phone').value = employee.phone || '';`
   - `public/js/modules/mitarbeiter/speichern.js`: `phone: document.getElementById('input-phone').value.trim() || null,` in the `employee` object.
   - If the list should show it: `public/js/modules/mitarbeiter/liste.js`.
6. **Tests:** in `99-tests/Integration/MitarbeiterEingabeTest.php` add an invalid case to the data provider `ungueltig()` (for example a 40-character number) and a test that a valid number is saved and logged. `99-tests/E2E/stammdaten.spec.js` has the UI flow for employees if you want to cover the dialog.

### Your own rule in the assignment check

Every assignment is checked by `AssignmentCheck::check()` (`api/services/AssignmentCheck.php`). It sorts reasons into three lists:

- `blocked`: never possible (absent, time conflict, required qualification missing) → 409
- `exception`: only as an explicit exception, for example a substitute; the planner confirms and the exception is logged → 409 `exception_possible` until confirmed
- `soft`: a notice the planner can override

The planning view shows the same classification before anything is saved, in `checkAssignment()` in `public/js/modules/smartshifts/helpers.js`. Both sides must agree.

Example (simplified): employees under 18 should not work shifts ending after 20:00 unless the planner confirms an exception.

1. **Server**, in `AssignmentCheck::check()` next to the other rules:

   ```php
   if ($employee['birth_date'] && self::isMinorOn((string)$employee['birth_date'], $date)
       && substr((string)$shift['end_time'], 0, 5) > '20:00') {
       $result['exception'][] = t('checks.minor_late_shift');
   }
   ```

   with a small helper `isMinorOn()` that compares the 18th birthday with the date. Times are stored as `HH:MM` or `HH:MM:SS` (shifts from imports and templates can carry seconds), and as text `'20:00:00' > '20:00'`; compare only the first five characters, as the code does with `substr(…, 0, 5)`. (Shifts across midnight end "before" they start; handle them if you have night shifts.)
2. **Client**, in `checkAssignment()` in `helpers.js`, with the same condition on `person.birth_date`, `shift.end_time.slice(0, 5)` and `date`:

   ```js
   report('🚫', t('ui_planning.check_minor_late_shift'), 'exception');
   ```

   `data.employees` carries `birth_date` already (the employee list returns all columns).
3. **Texts:** `'minor_late_shift'` in `api/lang/de/checks.php`, `'check_minor_late_shift'` in `api/lang/de/ui_planning.php`.
4. **Tests:** `99-tests/Integration/ZuweisungsPruefungTest.php` (`pruefe()` calls the check directly, `zuweisen()` goes through `AssignmentsController` and shows the 409); for the UI `99-tests/E2E/planung-pruefungen.spec.js`.

The same check also runs when shifts are imported or copied (`ImportController`) and when a shift's times change (`ShiftsController`), so the rule applies there without further work.

### Your own export

The print views are PHP templates in `exports/` (see `exports/README.md`), rendered by `ExportController` with the week's data from `ExportData`.

1. **Template** `exports/export_pdf_sign_in.php`, for example a sign-in sheet per day. Copy the structure of `exports/export_pdf_timeline.php`: it reads `$data->areas()`, `$data->shifts()`, `$data->assignments()`, `$data->days()`, builds its CSS as a string and wraps the page in `ExportHtml::begin($data, $title, $css)` and `ExportHtml::end()`. Escape every value with `ExportHtml::e()`. Dynamic colors go through `ExportHtml::styleClass()`, because the print view has its own Content-Security-Policy without style attributes.
2. **Controller method** in `api/controllers/ExportController.php`, modeled on `exportTimeline()`: `setExportSecurityHeaders()`, `requireAuth()`, `requireRole($user, self::MANAGING_ROLES)`, `$data = $this->exportData($user, $params)`, `logExport()`, then `return self::html(__DIR__ . '/../../exports/export_pdf_sign_in.php', get_defined_vars());`.
3. **Route** in `api/index.php` in the EXPORTS block: `$router->get('/export/sign-in/{year}/{week}', 'ExportController', 'exportSignIn', ['AuthMiddleware']);`
4. **Export token:** the window opens with a short-lived export token. Add the new path to the allowed scopes in `ExportController::createExportToken()` (the regular expression `export/(employees|areas|timeline|ics|ics-bulk)/`).
5. **Frontend:** a function in `public/js/core/exports.js` like `exportPDFTimeline()` (`exportWeek('sign-in', …)`), a button in the export menu in `public/html/partials/tabs/smartshifts.html` (next to `export-pdf-timeline`) and its entry in the action map in `public/js/modules/smartshifts/smartshifts.js`.
6. **Texts:** title in `api/lang/de/exports.php`, button and error text in `ui_planning.php` / `ui_app.php`.
7. **Tests:** `99-tests/Security/ExportTokenScopeTest.php` (the token works only for the export path it was requested for), `99-tests/Integration/ExportDatenTest.php`, and `99-tests/E2E/export.spec.js` (opens a print view and checks the content). Add the new type to the list in the test "Druckansichten" in `99-tests/E2E/csp.spec.js`, which checks that print views keep their own Content-Security-Policy.

A CSV download works the same way with `ApiResponse::content($csv, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="…"'])`; `AuditLogController` has an example.

### Your own colors and terms

Without code, in the app:

- **System → Branding:** app name (header, login, mails), primary color and logo. A primary color too light for text is darkened automatically (`public/js/core/branding.js`), so contrast stays readable.
- **Areas** and **shifts** have their own colors (areas tab, shift dialog).
- **System → Rollen:** the name of the shift lead, in singular, short form and plural (settings `lead_label_singular`, `lead_label_short`, `lead_label_plural`). Use it for "Teamleitung", "Kassenaufsicht", "Vorarbeiter" and so on.

In code:

- **Any other term** of the interface: change the text in `api/lang/de/`. The files are grouped by domain (`ui_planning.php`, `ui_employees.php`, `ui_leave.php`, …; server messages without the `ui_` prefix). Search for the text you see, change it in one place; keys stay the same. `99-tests/Unit/SprachdateiTest.php` keeps keys and texts in sync. A few E2E tests look for visible texts; adjust them when you rename what they click.
- **Defaults** for new installations (app name, lead labels, colors) are the second value of each key in `Settings::SCHEMA`.
- **Base colors** are CSS variables in `:root` at the top of `public/style.css` (`--primary-color`, `--success-color`, `--danger-color`, …). Keep the contrast: `99-tests/E2E/zugaenglichkeit.spec.js` checks it with axe-core.

### Hiding a feature

- **Without code:** **System → Branding → Einfache Ansicht** (setting `general.simple_mode`) hides leave, absences, reports, rules, communication, shift lead and qualifications. The data stays. Technically, elements with the attribute `data-nur-voll` are hidden by CSS when `<html data-ansicht="einfach">` (`public/style.css`).
- **One tab for everyone:** remove its button from `public/html/partials/layout/header.html` (for example `data-tab="berichte"` for reports), or give it `data-nur-voll` so simple mode hides it too. Tabs are initialized only when opened (`public/app.js`), so the rest keeps working.
- **One tab for some roles:** change the roles in its `data-rollen` attribute (`public/js/core/rollen.js` hides the element for the others).

Hiding is not a permission. The API routes stay reachable for the roles the controller allows. If a role must not use a feature at all, change the role check in the controller (`requireRole($user, self::ADMIN)` instead of a wider group) and add a test in `99-tests/Security/`. E2E specs that use the hidden feature will fail; remove or adjust them.

## Adding another language

The interface is German, and every visible text already sits in the language files, so translating is mostly text work. What exists today:

- `api/lang/de/*.php`: one file per domain, each returns `key => text`, placeholders as `{name}`.
- `texts()` in `api/helpers/functions.php` loads `api/lang/de/` (the directory is fixed there); `public/texte.php` hands the same texts to the browser; `t()` in PHP and in `public/js/core/i18n.js` look them up.
- There is no language switch yet: one installation has one language.

What a second language takes:

1. **Texts:** copy `api/lang/de/` to `api/lang/en/` and translate the values; keys stay. Keep the placeholders.
2. **Choosing the language:** make the directory in `texts()` configurable, for example with a new setting `general.language` in `Settings::SCHEMA` (allowed values `['de', 'en']`, plus `'language'` in `SettingsController::GENERAL_KEYS` and a field under System), a constant, or the `Accept-Language` header. `texts()` runs before the database is open in some places (`tools/setup.php`, `public/texte.php`), so a constant or environment variable is the simplest start. Fall back to `de` for missing keys if you translate step by step.
3. **Tests:** `99-tests/Unit/SprachdateiTest.php` reads `api/lang/de/` only; extend it so that every language has exactly the keys of `de`.
4. **Places that are still German outside the language files:**
   - `<html lang="de">` in `public/index.php`, the HTML pages and `ExportHtml::begin()`;
   - date and number formats: `toLocaleDateString('de-DE', …)` and similar in several JS files (search for `de-DE`), `date('d.m.Y')` in some PHP messages, the date picker locale `public/js/lib/flatpickr-de.js` in the portal;
   - seed data in `migrations/001_schema.sql`: names of absence types, special-leave reasons and public holidays (stored data, not texts; translate them in a new migration or in the app). Likewise the placeholder names of employees deleted or anonymized before the switch; new ones come from the language files;
   - defaults in `Settings::SCHEMA` (lead labels "Schichtleitung");
   - public holidays: German states and the import from feiertage-api.de (`PublicHolidaysController`), and the working-time defaults based on the German Working Hours Act (`general.break_after_6h`, `rest_period_hours`, …);
   - the changelog in `api/config/version.php`;
   - the stand-alone pages (`public/*.html`) keep the German text inside each `data-i18n` element as a fallback until the texts are loaded; `SprachdateiTest` checks that it equals the language file, so it must follow the language you choose for `de`;
   - umlaut transliteration (`ä` → `ae` …) when an absence type's id is derived from its name (`AbsenceTypes::idFromName`) and in export file names (`ExportController::fileName`);
   - the user handbook `03-docs/HANDBUCH.md` and the operator handbook `BETREIBERHANDBUCH.md`;
   - the E2E tests, which look for German texts in many places.

## Running a changed version for others (AGPL)

OwnShift is licensed under the AGPL-3.0. Whoever changes it and lets others use the changed version over a network (employees, a customer, other businesses) must offer those users the source code of exactly that version (section 13 of the license). The app has a link for this: **System → Branding → Adresse des Quelltexts** (setting `general.source_url`), shown as "Quelltext" on the sign-in page, in the footer of the main app and the update assistant, and in the employee portal. By default it points to the unchanged openOwnShift (`https://github.com/KOPFFREI-IT/openOwnShift`). After a change, publish your version (for example as a public fork) and enter its address there. An empty field hides the link; that is only fine where the AGPL does not require the offer, for example for an unchanged copy. Please also mark your version as changed (see the [License section of the README](../README.md#license)).

## When something goes wrong

- **A test fails after your change:** show the assistant the output and ask it to explain the cause before it changes anything.
- **The update assistant reports a failed migration:** nothing was changed (each migration runs in a transaction). Fix the migration, upload again, run the update again.
- **The page stays blank or a dialog does not open:** open the browser console. A Content-Security-Policy violation usually means an inline style or script slipped in.
- **Restoring:** the update assistant makes a backup in `data/backups/` before every database update; `BETREIBERHANDBUCH.md` describes the restore.
