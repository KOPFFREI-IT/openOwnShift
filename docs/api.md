# API response shape

Binding for all routes under `api.php/…`. The only exceptions are files (CSV, ICS, ZIP, the HTML print views, the backup), which are sent as files.

The API is built for the app's own interface. It is not a stable public API: routes and fields can change between versions.

## Success

```json
{ "data": <payload> }
```

- `data` is what the caller needs: an object, a list or `null`.
- No `success`, no `timestamp`, no fields next to `data`.
- A message for the interface, if needed, is in `data.message`. As a rule the interface shows its own texts from the language files.
- Warnings and notices (for example `warnings`, `conflicts`) belong inside `data`.

PHP: `return $this->ok($data, $status = 200);`

## Errors

```json
{ "error": { "code": "not_found", "message": "Mitarbeiter nicht gefunden", … } }
```

- `code`: a fixed English identifier in snake_case, for programs. The interface tells errors apart only by `code`, never by the text.
- `message`: text for people, from the language files.
- More fields only where the caller needs them (for example `reasons`), directly inside the `error` object.

PHP: `$this->fail($message, $status = 400, $code = null, array $extra = [])`. Without `$code` the default per status applies:

| Status | code |
|---|---|
| 400 | `invalid_input` |
| 401 | `unauthenticated` |
| 403 | `forbidden` |
| 404 | `not_found` |
| 409 | `conflict` |
| 413 | `too_large` |
| 422 | `invalid_input` |
| 429 | `too_many_requests` |
| 500 | `internal_error` |
| 503 | `unavailable` |

Unhandled errors are answered by the `ErrorHandler` with 500, `internal_error` and an `error_id` (the entry number in `logs/api-errors.log`); with `APP_ENV=development` the response also contains `exception`, `file`, `line` and `trace`.

### Own codes

Only where the caller must tell cases apart. Add new codes here, in alphabetical order.

- `allowance_overdrawn` (409): company holidays that deduct leave would bring leave accounts below zero (later years too, through the smaller carry-over), with `employees` (each with `id`, `name`, `years` with `year` and `available`); saving with `confirm_overdrawn` is possible
- `anonymized` (409): the employee is anonymized; changing, creating an account and anonymizing again are blocked
- `backup_failed` (500): the backup for download could not be created (`GET /system/backup`); the live file is never sent
- `duplicate_migrations` (503): two migration files share a number (core or `migrations/local/`); nothing runs until one of them is renamed
- `duplicate_name` (409): an active employee with the same name exists, with `existing_name`; creating with `confirm_duplicate_name` is possible
- `entitlements_change` (409): changed leave settings (`PUT /settings/leave`) would reset the entitlement of stored accounts of the current and later years, with `count` (number of accounts) and `year` (current year); nothing saved, saving with `confirm_entitlements` is possible
- `exception_possible` (409): a planning rule is broken (shift or assignment), with `reasons`; can be saved as an exception
- `foreign_database` (503): the database comes from another program line (unknown migrations) and cannot be continued
- `in_use` (409): the area is still in use and cannot be deleted
- `migration_failed` (500): the database update failed (`POST /system/migrations/run`), with `executed` and `failed` (per migration, `failed` with `error`)
- `name_taken` (409; 400 when creating an absence type whose id is taken): the name of an area, qualification, absence type or week template is taken
- `password_change_required` (403): the session is usable only after the password change (AuthMiddleware)
- `self_approval` (403): the request, cancellation, leave account (also annual leave and work days in the employee record), company holiday for selected employees or directly entered requestable absence belongs to the user's own employee record, and the setting `leave.self_approval` (`admins` = only admins, `nobody`, `all`) leaves the decision to a second person; lists mark such entries with `can_decide` (requests) and `can_edit` (allowances) = `false`
- `two_factor_key_unavailable` (500): the key of the two-factor sign-in cannot be stored or read (`.2fa-key` not writable, empty, incomplete or unreadable, or missing while users have 2FA secrets; `OWNSHIFT_2FA_KEY` not set)
- `update_required` (503): migrations are pending; business requests wait for the update assistant
- `zip_unavailable` (500): ZIP with all calendars without the PHP extension `zip`

## Input

Controllers read body and query through `Input` (`$this->body()`, `$this->query()`). A wrong type ends with 400 `invalid_input` and the field name in `error.field`. A field with `null` counts as not given (partial updates keep the value). **Exception:** `PUT /employees/{id}` replaces the employee's master data as a whole (`EmployeesController::masterDataFromInput()`, shared with `POST /employees`): a missing or `null` field gets its default, not the stored value (e-mail, birth date and leave days empty, no areas, all weekdays as work days, the switches their defaults). Always send the complete record, as the employee dialog does. Only where `null` explicitly resets a value does the controller check with `given()`, and says so in a comment (for example color and group of a shift, qualification, e-mail address, carry-over expiry). Where `null` makes sense neither as "not given" nor as "reset", it is 400 (for example `allowed` on the calendar feed, which toggles when not given). Switches accept `true`/`false`, `1`/`0`, `"1"`/`"0"` and `"true"`/`"false"`. Year and calendar week are checked by `week()`: without both, the current ISO week applies; a week that does not exist in the year is 400.

## Frontend

`public/js/core/api.js` returns the content of `data` on success. It throws errors as an `Error` with `status`, `code`, `message` and `details` (the whole `error` object). Callers check `err.code`, not `err.message`. `update_required` leads to the update assistant, `password_change_required` to the "change password" page.

A success response (2xx, JSON) without `data` is a server error (for example output before the response). `responseData()` does not pass it on as data but throws an error with `code` `invalid_response`; so do the test helpers (`99-tests/E2E/helpers.js`, `99-tests/Support/ControllerAntwort.php`), so such an error fails the test.
