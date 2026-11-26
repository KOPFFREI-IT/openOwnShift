#!/bin/bash
# Führt ausstehende Migrationen auf einer Datenbank-Datei aus, z. B. um den
# Update-Weg an einer Kopie einer bestehenden Installation zu prüfen:
#   cp data/dienstplan.db /tmp/kopie.db && bash 99-tests/migrate-test-db.sh /tmp/kopie.db

set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
TEST_DB="${1:?Pfad zur Datenbank angeben}"

# Verbindung, Zeitzone und Fremdschlüssel wie im Update-Assistenten (api/bootstrap.php)
php -r '
date_default_timezone_set("Europe/Berlin");
require $argv[2] . "/api/core/SqliteConnection.php";
require $argv[2] . "/api/core/MigrationManager.php";
$db = new SqliteConnection("sqlite:" . $argv[1]);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("PRAGMA journal_mode=WAL");
$db->exec("PRAGMA busy_timeout=10000");
$db->exec("PRAGMA foreign_keys=ON");
$mm = new MigrationManager($db, $argv[2] . "/migrations", $argv[1]);
if (!$mm->hasPendingMigrations()) {
    echo "Keine ausstehenden Migrationen.\n";
    exit(0);
}
$result = $mm->runMigrations();
echo "Migrationen: " . count($result["executed"]) . " ausgeführt\n";
if (!$result["success"]) {
    fwrite(STDERR, "FEHLER: " . $result["message"] . " " . ($result["failed"][0]["error"] ?? "") . "\n");
    exit(1);
}
' "$TEST_DB" "$PROJECT_DIR"
