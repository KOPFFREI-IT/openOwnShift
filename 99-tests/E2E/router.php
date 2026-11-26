<?php
/**
 * Router für den PHP-Testserver der E2E-Tests: setzt die Content-Security-Policy
 * aus public/.htaccess, damit die Tests sie wie im Apache-Betrieb durchsetzen
 * (php -S liest keine .htaccess). Wie dort bekommen hochgeladene Dateien
 * (uploads/) die Sandbox-Richtlinie, alle anderen die der Anwendung.
 */

$htaccess = (string)file_get_contents(__DIR__ . '/../../public/.htaccess');
preg_match_all('/Header set Content-Security-Policy "([^"]+)"/', $htaccess, $treffer);
$richtlinien = ['uploads' => null, 'app' => null];
foreach ($treffer[1] as $richtlinie) {
    $richtlinien[str_starts_with($richtlinie, 'sandbox;') ? 'uploads' : 'app'] = $richtlinie;
}
if ($richtlinien['uploads'] === null || $richtlinien['app'] === null) {
    fwrite(STDERR, "router.php: Content-Security-Policy für die Anwendung oder für uploads/ fehlt in public/.htaccess\n");
    exit(1);
}

$pfad = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$datei = realpath(__DIR__ . '/../../public' . $pfad);

// Hochgeladene Dateien selbst ausliefern: bei statischen Dateien verwirft der
// eingebaute Server die hier gesetzten Header. Wie in public/.htaccess nur der
// Ordner public/uploads/ (hier der Pfadanfang), nicht jeder Pfad mit "uploads"
if (preg_match('#^/uploads/#', $pfad)) {
    header('Content-Security-Policy: ' . $richtlinien['uploads']);
    header('X-Content-Type-Options: nosniff');
    if ($datei === false || !is_file($datei) || str_ends_with($datei, '.htaccess')) {
        http_response_code(404);
        return true;
    }
    $typen = ['svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon'];
    header('Content-Type: ' . ($typen[strtolower(pathinfo($datei, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    readfile($datei);
    return true;
}

// Wie in public/.htaccess: Die Druckansichten senden ihre eigene Richtlinie
if (!preg_match('#/api\.php/export/#', (string)($_SERVER['REQUEST_URI'] ?? ''))) {
    header('Content-Security-Policy: ' . $richtlinien['app']);
}

// HTML-Dateien selbst ausliefern: bei statischen Dateien verwirft der
// eingebaute Server die hier gesetzten Header
if ($datei !== false && is_file($datei) && str_ends_with($datei, '.html')) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($datei);
    return true;
}

return false;
