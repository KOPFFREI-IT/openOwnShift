<?php
/** Texts for weekly shifts and shift groups (ShiftsController) */
return [
    'week_required' => 'Jahr und KW erforderlich',
    'start_equals_end' => 'Beginn und Ende der Schicht dürfen nicht gleich sein',
    'weekday_invalid' => 'Ungültiger Wochentag (1 = Montag bis 7 = Sonntag)',
    'name_invalid' => 'Name der Schicht angeben (höchstens 100 Zeichen)',
    'fields_required' => 'Name, Bereich und Soll-Besetzung sind erforderlich',
    'group_forbidden' => 'Keine Berechtigung für diese Schichtgruppe',
    'group_invalid' => 'Ungültige Gruppe',
    'group_name_too_long' => 'Gruppenname höchstens 100 Zeichen',
    'create_failed' => 'Fehler beim Erstellen der Schicht',
    'id_required' => 'Wochenschicht-ID erforderlich',
    'weekday_change_has_assignments' => 'Die Schicht hat Zuweisungen. Bitte erst die Zuweisungen entfernen, dann den Wochentag ändern.',
    'update_failed' => 'Fehler beim Aktualisieren der Schicht',
    'assignment_reasons' => '{name} ({date}): {reasons}',
    'change_blocked' => 'Die Änderung passt nicht zu bestehenden Zuweisungen: {reasons}',
    'change_exception_only' => 'Bestehende Zuweisungen wären danach nur als Ausnahme möglich: {reasons}',
    'parent_required' => 'parent_shift_id erforderlich',
    'variant_create_failed' => 'Fehler beim Erstellen der Variante',
    'delete_failed' => 'Fehler beim Löschen der Schicht',
];
