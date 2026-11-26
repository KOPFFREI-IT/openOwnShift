<?php
/**
 * Print view "employees": one page per employee with their shifts of the
 * week (in the team and as shift lead), breaks, hours after breaks,
 * colleagues and shift lead. Included by ExportController::exportEmployees.
 *
 * @var ExportData $data
 * @var list<array<string, mixed>> $employees employees with a page of their own
 * @var bool $showColleagues
 * @var bool $showLead
 * @var bool $showShiftNames
 * @var bool $showColors
 */

$e = [ExportHtml::class, 'e'];
$leadLabels = $data->leadLabels();
$areas = array_column($data->areas(), null, 'id');
$shifts = array_column($data->shifts(), null, 'id');
['team' => $team, 'lead' => $lead] = $data->assignments();
$holidays = $data->holidays();
$companyHolidays = $data->companyHolidays();
$days = array_column($data->days(), null, 'date');

$css = '
    body { font-family: Arial, sans-serif; font-size: 10pt; }
    h1 { text-align: center; font-size: 18pt; margin-bottom: 5px; }
    .mitarbeiter-section { page-break-after: always; margin-bottom: 20px; }
    .mitarbeiter-section:last-child { page-break-after: auto; }
    h2 { font-size: 14pt; margin-top: 10px; margin-bottom: 5px; background: #2563eb; color: white; padding: 8px; }
    .info-box { background: #f1f5f9; padding: 10px; margin-bottom: 15px; border-left: 4px solid #2563eb; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 15px; }
    th, td { border: 1px solid #cbd5e1; padding: 6px; text-align: left; vertical-align: top; font-size: 9pt; }
    th { background: #f1f5f9; font-weight: bold; }
    .no-shifts { color: #94a3b8; font-style: italic; text-align: center; padding: 20px; }
    .leitung-badge { display: inline-block; background: #dbeafe; color: #1e40af; padding: 2px 6px; border-radius: 4px; font-size: 8pt; margin-left: 5px; }
    .leitung-name { background: #dbeafe; padding: 2px 4px; border-radius: 3px; margin-bottom: 2px; }
    .summary { background: #ecfdf5; padding: 8px; margin-top: 10px; border-left: 4px solid #10b981; font-weight: bold; }
    .overload { background: #fee2e2; border-left-color: #ef4444; }
    .tag-hinweis { padding: 1px 4px; font-size: 7pt; }
    .col-80 { width: 80px; } .col-70 { width: 70px; } .col-55 { width: 55px; } .col-140 { width: 140px; }
    .pausen { font-size: 8pt; color: #374151; } .pausen.leer { color: #94a3b8; }
    .ohne { color: #64748b; } .ueberlast { color: #991b1b; }
';

/**
 * Shifts of a person in the week (in the team or as shift lead), by day and start
 *
 * @return list<array{date: string, shift: array<string, mixed>, as_lead: bool}>
 */
$shiftsOf = function (string $personId) use ($team, $lead, $shifts): array {
    $own = [];
    foreach ($lead as $date => $byShift) {
        foreach ($byShift as $sid => $person) {
            if ($person['id'] === $personId && isset($shifts[$sid])) {
                $own["$date|$sid"] = ['date' => $date, 'shift' => $shifts[$sid], 'as_lead' => true];
            }
        }
    }
    foreach ($team as $date => $byShift) {
        foreach ($byShift as $sid => $people) {
            if (isset($shifts[$sid]) && in_array($personId, array_column($people, 'id'), true)) {
                $own["$date|$sid"] ??= ['date' => $date, 'shift' => $shifts[$sid], 'as_lead' => false];
            }
        }
    }
    usort($own, fn($a, $b) => [$a['date'], $a['shift']['start_time']] <=> [$b['date'], $b['shift']['start_time']]);
    return $own;
};

$html = ExportHtml::begin($data, t('exports.title', ['week' => $data->week(), 'year' => $data->year()]), $css);

foreach ($employees as $person) {
    $personId = (string)$person['id'];
    $own = $shiftsOf($personId);
    $total = array_sum(array_map(fn($s) => $s['shift']['net_hours'], $own));
    $target = (float)$person['weekly_hours'];

    $html .= '<div class="mitarbeiter-section"><h2>' . $e($person['name']) . '</h2>';
    $html .= '<div class="info-box">' . t('exports.planned_hours') . ' <strong>' . t('exports.hours', ['hours' => ExportHtml::hours($total)]) . '</strong>'
        . ($person['can_lead'] ? ' <span class="leitung-badge">' . $e($leadLabels['singular']) . '</span>' : '') . '</div>';

    if (!$own) {
        $html .= '<p class="no-shifts">' . t('exports.no_shifts_planned') . '</p></div>';
        continue;
    }

    $html .= '<table><thead><tr>'
        . '<th class="col-80">' . t('exports.col_date') . '</th><th class="col-70">' . t('exports.col_day') . '</th><th>' . t('exports.col_area') . '</th>'
        . '<th class="col-55">' . t('exports.col_from') . '</th><th class="col-55">' . t('exports.col_to') . '</th><th class="col-80">' . t('exports.col_breaks') . '</th>'
        . '<th class="col-55">' . t('exports.col_hours') . '</th><th class="col-140">' . $e(t('exports.col_colleagues', ['role' => $leadLabels['short']])) . '</th>'
        . '</tr></thead><tbody>';

    foreach ($own as ['date' => $date, 'shift' => $shift, 'as_lead' => $asLead]) {
        $sid = (string)$shift['id'];
        $area = $areas[$shift['area_id']] ?? ['name' => '?', 'color' => null];
        $label = $e($area['name']) . ($showShiftNames ? ' (' . $e($shift['name']) . ')' : '')
            . ($asLead ? ' <span class="leitung-badge">' . $e(t('exports.as_lead', ['role' => $leadLabels['short']])) . '</span>' : '');

        $coworkers = '';
        $shiftLead = $lead[$date][$sid] ?? null;
        if ($showLead && $shiftLead && $shiftLead['id'] !== $personId) {
            $coworkers .= '<div class="leitung-name"><strong>' . $e($leadLabels['short']) . ':</strong> ' . $e($shiftLead['name']) . '</div>';
        }
        $colleagues = $showColleagues
            ? array_column(array_filter($team[$date][$sid] ?? [], fn($p) => $p['id'] !== $personId), 'name')
            : [];
        if ($colleagues) {
            $coworkers .= '<div>' . $e(implode(', ', $colleagues)) . '</div>';
        }

        $breaks = ExportHtml::breaks($shift);
        $colorClass = $showColors ? ' class="' . ExportHtml::styleClass('border-left: 4px solid ' . color_from_input($area['color']) . '; padding-left: 8px;') . '"' : '';
        $html .= '<tr>'
            . '<td>' . $days[$date]['date_formatted'] . '</td>'
            . '<td>' . $days[$date]['weekday_name'] . ExportHtml::dayBadges($holidays, $companyHolidays, $date, true) . '</td>'
            . '<td' . $colorClass . '>' . $label . '</td>'
            . '<td>' . $e($shift['start_time']) . '</td>'
            . '<td>' . $e($shift['end_time']) . '</td>'
            . '<td class="pausen' . ($breaks === '' ? ' leer' : '') . '">' . ($breaks === '' ? '-' : $e($breaks)) . '</td>'
            . '<td>' . ExportHtml::hours($shift['net_hours']) . '</td>'
            . '<td>' . ($coworkers ?: '<span class="ohne">-</span>') . '</td>'
            . '</tr>';
    }
    $html .= '</tbody></table>';

    $over = $total - $target;
    $html .= '<div class="summary' . ($over > 0 ? ' overload' : '') . '">' . t('exports.total_planned_hours', ['hours' => ExportHtml::hours($total)])
        . ($over > 0 ? ' <span class="ueberlast">' . t('exports.overload', ['hours' => ExportHtml::hours($over)]) . '</span>' : '')
        . '</div></div>';
}

echo $html . ExportHtml::end();
