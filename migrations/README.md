# Database migrations

The migrations in this directory are the **only source of the database schema**. Neither the bootstrap nor controllers create tables or columns.

## How they run

- **Fresh install:** on the first API call (or in the setup wizard `tools/setup.php`) all migrations run in order.
- **Update:** after a new version has been uploaded, the app detects pending migrations at sign-in and sends admins to the update assistant (`public/update.html`). Only admins can start it; it downloads a backup first and also keeps one in `data/backups/` (the newest five are kept).
- **Until the update has run,** the API answers business requests with `503` and the error code `update_required`. Only what sign-in and the update assistant need stays reachable: login, logout, `auth/me`, password change, "forgot password" with reset, `system/version`, `system/backup`, `GET system/migrations`, `POST system/migrations/run`, `settings/branding` and `settings/password-requirements` (the list is in `api/index.php`). Code on this path may only use tables and columns that already existed in the version being updated from.

Operators need no shell access for this.

## Adding a migration

There are two kinds, with their own numbering:

| | Directory and file name | Stored as | For |
|---|---|---|---|
| Core | `migrations/NNN_description.sql` / `.php` | `NNN` | changes to OwnShift itself, shipped with every installation |
| Local | `migrations/local/local_NNN_description.sql` / `.php` | `local/NNN` | your own adaptations of an installation |

`NNN` is the next free three-digit number within its kind (local migrations start at `local_001_…`). Never change the number or name of a released migration. Two files with the same number within one kind are refused: the API answers `503` with `duplicate_migrations`, the sign-in page shows the message with the file names and nothing runs until one of them is renamed.

**Adapting your installation? Use `migrations/local/`.** A later OwnShift version will bring its own `002`, `003`, … If your adaptation were a core migration `002_…`, the update would skip OwnShift's `002` (the number counts as done) or report the database as foreign. Local migrations cannot collide with that:

- they run after the core migrations of the same update, in their own order (`local/001`, `local/002`, …);
- the update assistant lists them like the core ones (version `local/001`);
- a database whose local migrations are missing from the code (for example after uploading a package without your adaptations) is reported as foreign (`foreign_database`) and not continued, as with any unknown migration;
- `tools/build-dist.sh` copies `migrations/` completely, `local/` included, so your package carries your adaptations. When updating to a new OwnShift version, keep your `migrations/local/` (and your other changes) in your copy of the code.

Files in `migrations/local/` that do not match `local_NNN_name.sql|php` are ignored. Never rename or delete a local migration that has run: the database then counts as foreign and the app stops with `foreign_database` until the file is back.

Every migration needs a line `@description:`. The update assistant shows it, and a test checks that it exists.

### SQL (schema)

```sql
-- ============================================
-- Migration: local_002_employee_phone
-- @description: Phone number for employees
-- ============================================

ALTER TABLE employees ADD COLUMN phone TEXT;

CREATE TABLE IF NOT EXISTS example (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_example_name ON example(name);
```

New settings need no migration: add the key with its validation rule and default to `Settings::SCHEMA` (`api/services/Settings.php`). Without a stored value the default from the schema applies. To make it editable, allow it in an endpoint as well; a key in `general` goes into `SettingsController::GENERAL_KEYS` or gets its own endpoint (see rule 2 in `AGENTS.md`).

### PHP (data corrections)

For corrections that cannot be expressed in SQL. The file returns a function that receives the database connection. Classes from `api/` (services, helpers) are loaded by the MigrationManager beforehand and are available without `require`:

```php
<?php
/**
 * Migration: local_003_example_correction
 * @description: Recalculates X
 */
return function (PDO $db): void {
    // ...
};
```

### Rules

- `001_schema.sql` is the complete schema of the first version with its seed data (absence types, special-leave reasons, public holidays). Later changes are new migrations, never edits to `001`. A migration must run on every state a released version can have left behind.
- Use `CREATE TABLE IF NOT EXISTS`, `CREATE INDEX IF NOT EXISTS` and `INSERT OR IGNORE`.
- `ALTER TABLE … ADD COLUMN` is safe: the MigrationManager skips columns that already exist (SQLite has no `ADD COLUMN IF NOT EXISTS`).
- No own transactions (`BEGIN`/`COMMIT`). Every migration runs in a transaction of the MigrationManager and is rolled back completely and not marked as done if it fails.
- Migrations with `DROP TABLE` or `ALTER TABLE … RENAME` run on a separate connection with foreign keys switched off (for the SQLite table rebuild).
- Remove columns only by rebuilding the table (new table, copy the data, drop the old one, rename; carry over indexes, triggers and AUTOINCREMENT counters). `ALTER TABLE … DROP COLUMN` exists only from SQLite 3.35 on, and some hosts run older versions.
- Change production data only as a correction, and comment why.

## Internals

- The table `migrations` records every migration run with time and duration; `version` is `NNN` for core and `local/NNN` for local migrations.
- `migration_lock` prevents parallel runs. A lock older than five minutes counts as orphaned and is removed. The pre-migration backup in `data/backups/` is taken while the lock is held; the lock row is removed from the copy, so a restored backup does not block the next update.
- A database with migrations this code does not know (another program line) is not continued: the API answers `503` with `foreign_database`.

## Testing

The PHPUnit tests build their database from the full migration chain (`99-tests/bootstrap.php`), so a broken migration fails the whole test suite.

Check the update path on a copy of an existing database:

```bash
cp data/dienstplan.db /tmp/copy.db
bash 99-tests/migrate-test-db.sh /tmp/copy.db
```

## Troubleshooting

- **Migration failed:** the update assistant shows the error, which is also in `logs/php-errors.log`. The migration is not marked and the database is unchanged. Fix the error, upload a new version, start the update again.
- **Restore:** put the backup from `data/backups/pre-migration_*.db` (or the download from step 1 of the assistant) back as `data/dienstplan.db`.
