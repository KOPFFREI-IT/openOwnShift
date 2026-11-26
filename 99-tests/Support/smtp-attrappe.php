<?php
/**
 * Kleiner SMTP-Server für Tests: nimmt eine Verbindung an, spricht gerade so
 * viel SMTP, wie für den Versand nötig ist, und schreibt alles Empfangene in
 * die Datei aus dem ersten Argument. Der Port steht in der ersten Ausgabezeile.
 * Mit dem zweiten Argument "stumm" nimmt er die Verbindung an und schweigt.
 *
 *   php 99-tests/Support/smtp-attrappe.php /tmp/empfangen.txt [stumm]
 */

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0', $fehler, $meldung);
if (!$server) {
    fwrite(STDERR, "SMTP-Attrappe: $meldung\n");
    exit(1);
}
echo stream_socket_get_name($server, false), "\n";

$verbindung = stream_socket_accept($server, 30);
if (!$verbindung) {
    exit(0);
}
if (($argv[2] ?? '') === 'stumm') {
    sleep(120);
    exit(0);
}

$protokoll = fopen($argv[1], 'w');
$antworte = function (string $zeile) use ($verbindung): void {
    fwrite($verbindung, $zeile . "\r\n");
};
$antworte('220 attrappe ESMTP');
$inDaten = false;
while (($zeile = fgets($verbindung)) !== false) {
    fwrite($protokoll, $zeile);
    if ($inDaten) {
        if (rtrim($zeile, "\r\n") === '.') {
            $inDaten = false;
            $antworte('250 angenommen');
        }
        continue;
    }
    $befehl = strtoupper(substr($zeile, 0, 4));
    if ($befehl === 'EHLO' || $befehl === 'HELO') {
        $antworte('250 attrappe');
    } elseif ($befehl === 'DATA') {
        $inDaten = true;
        $antworte('354 weiter');
    } elseif ($befehl === 'QUIT') {
        $antworte('221 bis dann');
        break;
    } else {
        $antworte('250 ok');
    }
}
fclose($protokoll);
