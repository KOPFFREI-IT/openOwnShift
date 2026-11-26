<?php
/** Texts for availability rules of employees (AvailabilityRulesController, AvailabilityRules) */
return [
    'kind_invalid' => 'Art der Regel (kind) muss weekday oder time_window sein',
    'weekdays_invalid' => 'Mindestens einen Wochentag als Zahl von 1 (Montag) bis 7 (Sonntag) angeben',
    'times_invalid' => 'Von und Bis im Format HH:MM angeben',
    'strictness_invalid' => 'Verbindlichkeit (strictness) muss hard oder soft sein',
    'validity_invalid' => 'Gültigkeit im Format YYYY-MM-DD angeben',
    'validity_reversed' => 'Gültig bis darf nicht vor Gültig von liegen',
    'description_too_long' => 'Beschreibung höchstens 200 Zeichen',
    'shifts_conflict' => 'Der Mitarbeiter hat bereits geplante Schichten, die gegen die Regel verstoßen',
    'not_found' => 'Regel nicht gefunden',
    'employee_required' => 'employee_id erforderlich',
    'summary' => 'Verfügbarkeitsregel {days}',
    'summary_described' => 'Verfügbarkeitsregel {days} ({description})',
    'summary_time' => 'Verfügbarkeitsregel {days}: {from} - {to} Uhr',
    'summary_time_described' => 'Verfügbarkeitsregel {days}: {from} - {to} Uhr ({description})',
];
