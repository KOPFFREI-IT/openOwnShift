<?php
/**
 * Erzeugt die Datenbank für die E2E-Tests: vollständige Migrationskette und
 * ein kleiner, fester Betrieb. Alle Termine liegen relativ zum heutigen Datum.
 *
 *   php 99-tests/E2E/testdaten.php data/e2e.db
 *
 * Logins (Passwort jeweils "playwright123"):
 *   playwright_admin, playwright_planer, playwright_urlaubsverwalter,
 *   playwright_user (Mitarbeiterin "Paula Portal"),
 *   playwright_ohne_ma (Rolle Mitarbeiter ohne zugeordneten Mitarbeiter)
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/api/core/MigrationManager.php';

$datei = $argv[1] ?? $root . '/data/e2e.db';
foreach (['', '-wal', '-shm'] as $endung) {
    if (file_exists($datei . $endung)) {
        unlink($datei . $endung);
    }
}

$db = new PDO('sqlite:' . $datei);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA journal_mode=WAL');

ini_set('error_log', sys_get_temp_dir() . '/ownshift-e2e-migration.log');
$ergebnis = (new MigrationManager($db, $root . '/migrations', $datei))->runMigrations();
if (!$ergebnis['success']) {
    fwrite(STDERR, 'Migrationen fehlgeschlagen: ' . $ergebnis['message'] . ' ' . ($ergebnis['failed'][0]['error'] ?? '') . "\n");
    exit(1);
}
$backups = dirname($datei) . '/backups';
array_map('unlink', glob($backups . '/pre-migration_*.db') ?: []);

$db->exec('PRAGMA foreign_keys=ON');
$db->beginTransaction();

$einfuegen = function (string $tabelle, array $zeile) use ($db): void {
    $spalten = implode(', ', array_keys($zeile));
    $platzhalter = implode(', ', array_fill(0, count($zeile), '?'));
    $db->prepare("INSERT INTO {$tabelle} ({$spalten}) VALUES ({$platzhalter})")->execute(array_values($zeile));
};

$db->exec("INSERT OR REPLACE INTO settings (section, key, value) VALUES ('general', 'app_name', 'OwnShift Testbetrieb')");

$einfuegen('areas', ['id' => 'b-kasse', 'name' => 'Kasse', 'color' => '#2563eb']);
$einfuegen('areas', ['id' => 'b-lager', 'name' => 'Lager', 'color' => '#16a34a']);

$moFr = '1,2,3,4,5';
$mitarbeiter = [
    ['ma-paula', 'Paula Portal', 40, ['b-kasse'], $moFr, 0],
    ['ma-karl', 'Karl Kasse', 40, ['b-kasse'], $moFr, 1],
    ['ma-lena', 'Lena Lager', 40, ['b-lager'], $moFr, 1],
    ['ma-tim', 'Tim Teilzeit', 20, ['b-kasse', 'b-lager'], '1,3,5', 0],
    ['ma-sara', 'Sara Springer', 30, ['b-kasse', 'b-lager'], $moFr, 0],
];
$jahr = (int)date('Y');
foreach ($mitarbeiter as [$id, $name, $stunden, $bereiche, $work_days, $lead]) {
    $einfuegen('employees', [
        'id' => $id,
        'name' => $name,
        'weekly_hours' => $stunden,
        'can_lead' => $lead,
        'email' => strtolower(explode(' ', $name)[0]) . '@example.test',
        'active' => 1,
        'work_days' => $work_days,
        'work_days_strict' => 1,
    ]);
    foreach ($bereiche as $bereich) {
        $einfuegen('employee_areas', ['employee_id' => $id, 'area_id' => $bereich]);
    }
    foreach ([$jahr, $jahr + 1] as $kontingentJahr) {
        $einfuegen('leave_allowances', [
            'employee_id' => $id,
            'absence_type_id' => 'vacation',
            'year' => $kontingentJahr,
            'entitlement' => 30,
        ]);
    }
}

$passwort = password_hash('playwright123', PASSWORD_DEFAULT);
foreach ([
    ['pw-admin', 'playwright_admin', 'admin', null],
    ['pw-planer', 'playwright_planer', 'planner', null],
    ['pw-urlaubsverwalter', 'playwright_urlaubsverwalter', 'leave_manager', null],
    ['pw-user', 'playwright_user', 'employee', 'ma-paula'],
] as [$id, $username, $rolle, $maId]) {
    $einfuegen('users', [
        'id' => $id,
        'username' => $username,
        'password_hash' => $passwort,
        'role' => $rolle,
        'employee_id' => $maId,
        'active' => 1,
        'must_change_password' => 0,
    ]);
}

// Früh- und Spätschicht Mo-Fr in der aktuellen und der nächsten Kalenderwoche
foreach ([0, 7] as $versatz) {
    $tag = strtotime("+{$versatz} days");
    $kwJahr = (int)date('o', $tag);
    $kw = (int)date('W', $tag);
    foreach ([1, 2, 3, 4, 5] as $wochentag) {
        $einfuegen('shifts', [
            'year' => $kwJahr, 'week' => $kw, 'weekday' => $wochentag, 'area_id' => 'b-kasse',
            'name' => 'Frühschicht', 'start_time' => '06:00', 'end_time' => '14:00', 'hours' => 8, 'required_staff' => 2,
            'needs_lead' => 0, 'color' => '#2563eb',
        ]);
        $einfuegen('shifts', [
            'year' => $kwJahr, 'week' => $kw, 'weekday' => $wochentag, 'area_id' => 'b-lager',
            'name' => 'Spätschicht', 'start_time' => '14:00', 'end_time' => '22:00', 'hours' => 8, 'required_staff' => 1,
            'needs_lead' => 0, 'color' => '#16a34a',
        ]);
    }
}

// ---- Ergänzungen für Navigation und Portal ----

// Konto mit Rolle Mitarbeiter, aber ohne zugeordneten Mitarbeiter
$einfuegen('users', [
    'id' => 'pw-ohne-ma',
    'username' => 'playwright_ohne_ma',
    'password_hash' => $passwort,
    'role' => 'employee',
    'employee_id' => null,
    'active' => 1,
    'must_change_password' => 0,
]);

$db->commit();
echo "Testdatenbank erstellt: {$datei}\n";
