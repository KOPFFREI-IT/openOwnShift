<?php
/** Texts for sign-in, sessions, passwords and two-factor sign-in (AuthController, Auth) */
return [
    'login_ip_throttled' => 'Zu viele fehlgeschlagene Anmeldungen von dieser Adresse. Bitte in 15 Minuten erneut versuchen.',
    'login_failed' => 'Login failed',
    'not_logged_in' => 'Nicht angemeldet',
    'device_unknown' => 'Unbekanntes Gerät',
    'device_on_system' => '{browser} auf {system}',
    'password_change_failed' => 'Passwort konnte nicht geändert werden',
    'old_password_wrong' => 'Altes Passwort ist falsch',
    'reset_identifier_required' => 'Benutzername oder E-Mail-Adresse erforderlich',
    'too_many_requests' => 'Zu viele Anfragen. Bitte später erneut versuchen.',
    'token_missing' => 'Token fehlt',
    'new_password_required' => 'Neues Passwort erforderlich',
    'reset_link_invalid' => 'Ungültiger oder abgelaufener Link',
    'password_reset_done' => 'Passwort wurde erfolgreich geändert. Sie können sich jetzt anmelden.',
    'reset_mail_subject' => 'OwnShift - Passwort zurücksetzen',
    'reset_mail_body' => "Hallo {name},

Sie haben eine Anfrage zum Zurücksetzen Ihres Passworts für unsere OwnShift-Instanz gestellt.

Klicken Sie auf den folgenden Link, um ein neues Passwort zu setzen:
{url}

Dieser Link ist 1 Stunde gültig.

Falls Sie diese Anfrage nicht gestellt haben, können Sie diese E-Mail ignorieren. Ihr Passwort bleibt unverändert.",
    'password_min_length' => 'Passwort muss mindestens {min} Zeichen lang sein',
    'password_needs_uppercase' => 'Passwort muss mindestens einen Großbuchstaben enthalten',
    'password_needs_lowercase' => 'Passwort muss mindestens einen Kleinbuchstaben enthalten',
    'password_needs_digit' => 'Passwort muss mindestens eine Zahl enthalten',
    'password_needs_special' => 'Passwort muss mindestens ein Sonderzeichen enthalten',
    'password_equals_username' => 'Passwort darf nicht dem Benutzernamen entsprechen',
    'password_contains_username' => 'Passwort darf den Benutzernamen nicht enthalten',
    'password_invalid' => 'Passwort ungültig',
    'two_factor_locked' => 'Zu viele fehlgeschlagene 2FA-Versuche. Bitte versuchen Sie es in 15 Minuten erneut.',
    'two_factor_code_invalid' => 'Ungültiger 2FA-Code',
    'two_factor_too_many_failures' => 'Zu viele Fehlversuche. Bitte versuchen Sie es in 15 Minuten erneut.',
    'two_factor_confirm_required' => 'Passwort und Code erforderlich',
    'two_factor_confirm_invalid' => 'Passwort oder Code ungültig',
    'two_factor_not_enabled' => '2FA ist nicht aktiviert',
    'two_factor_key_invalid' => 'Der Schlüssel für die Zwei-Faktor-Anmeldung (Datei .2fa-key im Programmordner) ist leer, unvollständig oder nicht lesbar. Bitte die gesicherte Datei zurücklegen oder OWNSHIFT_2FA_KEY setzen (siehe Betreiberhandbuch).',
    'two_factor_key_missing' => 'Der Schlüssel für die Zwei-Faktor-Anmeldung fehlt (weder die Datei .2fa-key im Programmordner noch OWNSHIFT_2FA_KEY), obwohl Benutzer die Zwei-Faktor-Anmeldung eingerichtet haben. Bitte die gesicherte Datei zurücklegen oder die Umgebungsvariable wieder setzen (siehe Betreiberhandbuch). Bis dahin gelten nur die Backup-Codes.',
    'two_factor_key_not_writable' => 'Der Schlüssel für die Zwei-Faktor-Anmeldung lässt sich nicht speichern. Bitte die Datei .2fa-key im Programmordner beschreibbar machen oder OWNSHIFT_2FA_KEY setzen (siehe Betreiberhandbuch).',
    'two_factor_already_enabled' => '2FA ist bereits aktiviert',
    'two_factor_setup_fields_required' => 'Passwort, Secret und Code erforderlich',
    'two_factor_setup_code_invalid' => 'Ungültiger Code. Bitte versuchen Sie es erneut.',
    'two_factor_reset_admin_only' => 'Nur Administratoren können 2FA zurücksetzen',
    'two_factor_reset_user_id_required' => 'User-ID erforderlich',
    'two_factor_reset_self' => 'Die eigene Zwei-Faktor-Anmeldung lässt sich nur unter „Mein Konto“ mit Passwort und Code abschalten.',
    'two_factor_reset_user_not_found' => 'User nicht gefunden',
    'two_factor_reset_done' => "2FA für '{username}' wurde zurückgesetzt",
    'two_factor_users_admin_only' => 'Nur Administratoren',
    // Eine Meldung für unbekannten Benutzer, falsches Passwort und gesperrtes Konto:
    // unterschiedliche Texte würden verraten, welche Benutzernamen existieren
    'login_failed_generic' => 'Anmeldung fehlgeschlagen. Nach mehreren Fehlversuchen ist das Konto für einige Minuten gesperrt.',
    // Antwort auf "Passwort vergessen", ob es das Konto gibt oder nicht
    'reset_requested' => 'Falls ein Benutzer mit diesen Daten existiert, wurde eine E-Mail mit Anweisungen zum Zurücksetzen des Passworts versendet.',
];
