#!/bin/bash
# Startet den PHP-Testserver für die E2E-Tests auf einer frisch erzeugten
# Datenbank (data/e2e-PORT.db). Wird von playwright.config.js aufgerufen.

set -e

PROJEKT="$(cd "$(dirname "$0")/../.." && pwd)"
PORT="${PORT:-3334}"
DB="$PROJEKT/data/e2e-$PORT.db"

php "$PROJEKT/99-tests/E2E/testdaten.php" "$DB"
DIENSTPLAN_TEST_DB="$DB" OWNSHIFT_DB_STRICT=1 PHP_CLI_SERVER_WORKERS="${WORKERS:-4}" exec php -S "localhost:$PORT" -t "$PROJEKT/public" "$PROJEKT/99-tests/E2E/router.php"
