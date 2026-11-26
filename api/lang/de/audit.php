<?php
/** Texts for the audit log view and export (AuditLogController); CSV header separated by semicolons */
return [
    'csv_header' => 'ID;Zeitpunkt;Benutzer;Aktion;Typ;Objekt-ID;Objekt;IP-Adresse',
    'csv_truncated' => 'Hinweis: gekürzt auf die neuesten {count} von {total} Einträgen',
    'retention_too_short' => 'Mindestens 6 Monate Aufbewahrungsfrist erforderlich',

    // Entries of the audit log (object names and reasons). They are stored
    // with the entry: changing a text here leaves earlier entries as they are.
    'value_changed' => 'geändert',
    'export_entries' => '{count} Einträge exportiert',
    'purge_entries' => '{count} Einträge gelöscht, älter als {date}',
    'retention_settings' => 'Protokoll-Einstellungen',
    'cleanup_done' => '{count} Datensätze bereinigt (älter als {months} Monate)',
    'cleanup_export' => 'Datenexport: {category} (älter als {months} Monate)',
    'data_retention' => 'Daten-Aufbewahrungsfrist',
    'leave_settings' => 'Urlaubseinstellungen',
    'leave_rules_kept' => 'Bisherige Urlaubsregeln für abgeschlossene Jahre gesichert',
    'holidays_import' => 'Feiertage {year}',
    'holidays_import_state' => 'Feiertage {year} ({state})',
    'mail_settings' => 'SMTP-Konfiguration',
    'mail_notifications' => 'Benachrichtigungsadressen',
    'lead_labels' => 'Rollen-Labels',
    'branding' => 'Branding',
    'logo' => 'Logo',
    'general_settings' => 'Systemkonfiguration',
    'shift_rules' => 'Wochenend-, Nacht- und Feiertagsregeln',
    'calendar_settings' => 'Kalender-Einstellungen',
    'display_settings' => 'Display-Einstellungen',
    'display_pin_failed' => 'Falsche Display-PIN',
    'team_link' => 'Wochenplan-Link',
    'backup' => 'Sicherung der Datenbank',
    'pool_weekend' => 'Wochenend-Pool',
    'pool_night' => 'Nacht-Pool',
    // Reasons of a recalculation of absence days (LeaveAllowanceService::recalculateDays)
    'recalc_counted_weekdays' => 'Berechnungstage geändert',
    'recalc_holiday_created' => 'Feiertag angelegt',
    'recalc_holiday_updated' => 'Feiertag geändert',
    'recalc_holiday_deleted' => 'Feiertag gelöscht',
    'recalc_holidays_imported' => 'Feiertage importiert',
    'recalc_state_changed' => 'Bundesland geändert',
];
