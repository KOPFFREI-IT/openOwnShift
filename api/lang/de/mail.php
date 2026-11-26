<?php
/** Texts for e-mails: subjects, bodies, sending results (EmailController, EmailService) */
return [
    'recipient_required' => 'employee_id, year und week erforderlich',
    'not_a_recipient' => 'Der Mitarbeiter ist in dieser Woche in keinem freigegebenen Bereich eingeplant, ist inaktiv oder hat keine E-Mail-Adresse.',
    'send_failed' => 'E-Mail konnte nicht gesendet werden',
    'address_required' => 'E-Mail-Adresse erforderlich',
    'disabled_save_first' => 'Der E-Mail-Versand ist ausgeschaltet. Bitte erst in den E-Mail-Einstellungen einschalten und speichern.',
    'not_configured' => 'E-Mail-Versand ist nicht konfiguriert oder deaktiviert',
    'password_undecryptable' => 'Das gespeicherte SMTP-Passwort lässt sich nicht entschlüsseln (Schlüssel fehlt oder wurde ersetzt). Bitte in den E-Mail-Einstellungen neu eingeben.',
    'key_missing' => 'Der Schlüssel für das SMTP-Passwort fehlt (weder die Datei .smtp-key im Programmordner noch OWNSHIFT_SMTP_KEY). Bitte die gesicherte Datei zurücklegen bzw. die Umgebungsvariable wieder setzen oder das Passwort in den E-Mail-Einstellungen neu eingeben.',
    'key_not_writable' => 'Der Schlüssel für das SMTP-Passwort kann nicht gespeichert werden (Hauptverzeichnis nicht beschreibbar).',
    'closing' => "Mit freundlichen Grüßen\n{sender}",
    'ics_subject' => 'Dienstplan KW {week}/{year} - {name}',
    'ics_body' => "Hallo {name},\n\n"
        . "anbei erhalten Sie Ihren persönlichen Dienstplan für Kalenderwoche {week}/{year} als ICS-Datei.\n\n"
        . 'Sie können diese Datei in Ihrem Kalender (Outlook, Google Calendar, Apple Kalender, etc.) importieren.',
    'ics_sent' => 'E-Mail erfolgreich versendet',
    'ics_failed' => 'E-Mail konnte nicht versendet werden',
    'test_subject' => 'Test-E-Mail - Dienstplan-System',
    'test_body' => "Dies ist eine Test-E-Mail vom Dienstplan-System.\n\n"
        . "Ihre SMTP-Konfiguration funktioniert korrekt.\n\n"
        . "Server: {host}:{port}\n"
        . "Verschlüsselung: {encryption}\n"
        . 'Absender: {sender}',
    'test_sent' => 'Test-E-Mail erfolgreich versendet',
    'test_failed' => 'Test-E-Mail konnte nicht versendet werden',
    'invitation_subject' => 'Willkommen bei {app} - Ihre Zugangsdaten',
    'invitation_body' => 'Hallo {name},

willkommen bei {app}!

Ihr Benutzerkonto wurde erstellt. Sie können sich jetzt mit folgenden Zugangsdaten anmelden:

Login-URL: {url}
Benutzername: {username}
Passwort: {password}

Bitte ändern Sie Ihr Passwort beim ersten Login aus Sicherheitsgründen.

Nach dem Login im Mitarbeiter-Portal können Sie:
- Ihren Dienstplan einsehen
- Urlaubsanträge stellen
- Ihre Verfügbarkeiten und Arbeitstage verwalten

Bei Fragen wenden Sie sich bitte an Ihren Administrator.',
    'change_subject' => 'Änderung in Ihrem Dienstplan - KW {week}/{year}',
    'change_intro' => "Hallo {name},\n\nes gab Änderungen in Ihrem Dienstplan für KW {week}/{year}:",
    'change_shift_fallback' => 'Schicht',
    'change_new_times' => '(jetzt {start}-{end} Uhr)',
    'change_assignment_add' => '+ NEUE Schicht: {shift} am {date}',
    'change_assignment_remove' => '- ENTFERNT: {shift} am {date}',
    'change_assignment_change' => '~ GEÄNDERT: {shift} am {date}{times}',
    'change_lead_add' => '+ NEU als {role}: {shift} am {date}',
    'change_lead_remove' => '- NICHT MEHR {role}: {shift} am {date}',
    'change_other' => '• Änderung am {date}',
    'change_outro' => "Bitte überprüfen Sie Ihren aktualisierten Dienstplan im Mitarbeiter-Portal.\nIhr Kalender-Abonnement wurde ebenfalls aktualisiert.",
];
