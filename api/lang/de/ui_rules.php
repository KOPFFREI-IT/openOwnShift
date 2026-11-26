<?php
/** User interface of availability rules: rules tab (regeln.html, js/modules/regeln) and the rule summary (js/services/verfuegbarkeitsregeln.js) */
return [
    // Reiter Regeln
    'tab_title' => 'Verfügbarkeitsregeln verwalten',
    'add' => '+ Neue Regel',
    'filter_all_employees' => 'Alle Mitarbeiter',
    'filter_all_types' => 'Alle Typen',
    'type_weekday' => 'Wochentag',
    'type_time_window' => 'Wochentag + Zeitraum',
    'filter_all_strictness' => 'Alle Härten',
    'strictness_hard' => 'Hart 🚫',
    'strictness_soft' => 'Weich ℹ️',
    'filter_all_status' => 'Alle Status',
    'status_active' => 'Aktiv',
    'status_inactive' => 'Inaktiv',
    'search_placeholder' => '🔍 Suche in Beschreibung...',
    'filter_only_valid' => 'Nur aktuell gültig',
    'filter_reset' => 'Zurücksetzen',
    'filter_count' => '{shown} von {total} Regeln',
    'col_employee' => 'Mitarbeiter',
    'col_type' => 'Typ',
    'col_weekdays' => 'Wochentage',
    'col_time' => 'Zeitraum',
    'col_rule' => 'Regel',
    'col_availability' => 'Verfügbarkeit',
    'col_description' => 'Beschreibung',
    'col_validity' => 'Gültigkeit',
    'col_status' => 'Status',
    'col_actions' => 'Aktionen',

    // Liste
    'none' => 'Noch keine Regeln definiert.',
    'create_first' => 'Erste Regel erstellen',
    'none_found' => 'Keine Regeln gefunden.',
    'reset_filter' => 'Filter zurücksetzen',
    'not_at_this_time' => 'Nicht zu dieser Zeit',
    'not_available' => 'Nicht verfügbar',
    'only_at_this_time' => 'Nur zu dieser Zeit',
    'only_these_days' => 'Nur an diesen Tagen',
    'unlimited' => 'Unbegrenzt',
    'toggle_active' => '✓ Aktiv',
    'toggle_inactive' => '✗ Inaktiv',
    'edit' => 'Bearbeiten',
    'delete' => 'Löschen',
    'toggle_error' => 'Fehler beim Aktivieren/Deaktivieren der Regel.',
    'delete_confirm' => 'Diese Regel wirklich löschen?',
    'delete_error' => 'Fehler beim Löschen der Regel.',

    // Zusammenfassung einer Regel
    'summary_time_window' => '{days}: {from} - {to} Uhr',

    // Namen von Feldern ohne sichtbare Beschriftung (aria-label)
    'filter_employee_label' => 'Nach Mitarbeiter filtern',
    'filter_type_label' => 'Nach Typ filtern',
    'filter_strictness_label' => 'Nach Härte filtern',
    'filter_status_label' => 'Nach Status filtern',
    'search_label' => 'Regeln durchsuchen',
];
