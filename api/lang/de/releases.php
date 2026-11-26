<?php
/** Texts for week releases per area, warnings and the release mail (WeekReleasesController) */
return [
    'week_required' => 'Jahr und KW sind erforderlich',
    'warning_understaffed' => '{day} - {shift} ({assigned}/{required} besetzt)',
    'warning_no_lead' => '{day} - {shift} (keine Schichtleitung)',
    'notify_employees_invalid' => 'notify_employees als Liste von Objekten mit id angeben',
    'mail_subject' => 'Dienstplan KW {week}/{year} freigegeben',
    'mail_body' => "Hallo {name},\n\nder Dienstplan für KW {week}/{year} ({from} – {to}) wurde freigegeben.\n\nSie können Ihre Schichten jetzt im Mitarbeiterportal oder in Ihrem Kalender-Abo einsehen.",
];
