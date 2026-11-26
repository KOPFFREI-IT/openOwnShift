<?php
/** Texts of the update assistant (MigrationManager) */
return [
    'duplicate_numbers' => 'Mehrere Migrationen haben dieselbe Nummer: {files}. Es wurde nichts ausgeführt. Bitte eine der Dateien auf die nächste freie Nummer umbenennen, das Paket erneut hochladen und das Update neu starten.',
    'locked' => 'Migrationen werden bereits von einem anderen Prozess ausgeführt. Bitte warten...',
    'none_pending' => 'Keine ausstehenden Migrationen gefunden.',
    'dry_run' => 'Dry-Run: {count} Migrationen würden ausgeführt werden.',
    'executed' => '{count} Migration(en) erfolgreich ausgeführt.',
    'failed' => 'Migration fehlgeschlagen: {name}.',
    'error' => 'Fehler beim Ausführen der Migrationen: {message}',
    'file_unreadable' => 'Konnte Migration-Datei nicht lesen: {file}',
    'php_not_callable' => 'PHP-Migration {file} gibt keine Funktion zurück',
    'wal_busy' => 'WAL nicht vollständig eingearbeitet, die Datenbank wird gerade gelesen',
    'copy_failed' => 'Kopie nach {target} fehlgeschlagen',
];
