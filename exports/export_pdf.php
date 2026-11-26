<?php
/**
 * Print view "areas": one table per day, areas as rows, shifts on an hourly
 * grid. Included by ExportController::exportAreas.
 *
 * @var ExportData $data
 * @var bool $showShiftNames
 * @var bool $showColors
 */

$e = [ExportHtml::class, 'e'];
$leadLabels = $data->leadLabels();
$areas = $data->areas();
$shifts = $data->shifts();
['team' => $team, 'lead' => $lead] = $data->assignments();
$notes = $data->notes();
$holidays = $data->holidays();
$companyHolidays = $data->companyHolidays();

$css = '
    body { font-family: Arial, sans-serif; font-size: 10pt; }
    h1 { text-align: center; font-size: 18pt; margin-bottom: 5px; }
    h2 { font-size: 14pt; margin-top: 20px; margin-bottom: 10px; background: #2563eb; color: white; padding: 8px; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 15px; page-break-inside: auto; table-layout: fixed; }
    th, td { border: 1px solid #cbd5e1; padding: 6px; text-align: left; vertical-align: top; font-size: 9pt; }
    th { background: #f1f5f9; font-weight: bold; }
    .bereich-name { font-weight: bold; background: #f8fafc; }
    .empty { color: #94a3b8; font-style: italic; }
    .page-break { page-break-after: always; }
    .gruppe { margin-bottom: 3px; padding: 2px 4px; background: #f0f9ff; border-left: 3px double #3b82f6; border-radius: 2px; }
    .variante { margin: 3px 0 2px 8px; padding: 2px 4px; background: #f8fafc; border-left: 2px solid #94a3b8; border-radius: 2px; font-size: 8pt; font-weight: 600; }
    .leitung { margin-bottom: 3px; padding: 2px 4px; background: #dbeafe; border-left: 2px solid #3b82f6; }
    .leitung-fehlt { margin-bottom: 3px; padding: 2px 4px; background: #fee2e2; border-left: 2px solid #ef4444; color: #991b1b; font-style: italic; }
    .person { margin-bottom: 2px; }
    .eingerueckt { margin-left: 12px; }
    .zeit { font-size: 8pt; color: #64748b; }
    .schicht-kopf { margin-bottom: 3px; }
    .spalte-bereich { width: 90px; }
    .zeitraum-kopf { text-align: center; }
    .stunde { text-align: center; font-weight: normal; font-size: 7pt; color: #94a3b8; padding: 1px; }
    .block { background: #f8fafc; }
';

/** Shift lead, team and notices of a shift */
$staffing = function (array $shift, string $date, bool $indented) use ($team, $lead, $leadLabels, $e): string {
    $class = $indented ? ' eingerueckt' : '';
    $sid = (string)$shift['id'];
    $html = '';
    if ($shift['needs_lead']) {
        $html .= isset($lead[$date][$sid])
            ? '<div class="leitung' . $class . '">' . $e($leadLabels['short']) . ': ' . $e($lead[$date][$sid]['name']) . '</div>'
            : '<div class="leitung-fehlt' . $class . '">' . $e(t('exports.lead_missing', ['role' => $leadLabels['singular']])) . '</div>';
    }
    $people = $team[$date][$sid] ?? [];
    if (!$people && (int)$shift['required_staff'] > 0) {
        $html .= '<div class="empty' . $class . '">' . t('exports.not_staffed') . '</div>';
    }
    foreach ($people as $person) {
        $html .= '<div class="person' . $class . '">' . $e($person['name']) . '</div>';
    }
    return $html;
};

/** Time of a shift with breaks */
$time = function (array $shift) use ($e): string {
    $breaks = ExportHtml::breaks($shift);
    return $e($shift['start_time'] . '-' . $shift['end_time']) . ($breaks !== '' ? ' ' . $e(t('exports.break', ['breaks' => $breaks])) : '');
};

/** Content of a block: a single shift or a shift group with its variants */
$block = function (array $shiftsInBlock, string $date) use ($showShiftNames, $staffing, $time, $e): string {
    $first = $shiftsInBlock[0];
    if (empty($first['group_id'])) {
        $header = $showShiftNames
            ? '<div class="schicht-kopf"><strong>' . $e($first['name']) . '</strong> <span class="zeit">' . $time($first) . '</span></div>'
            : '';
        return $header . $staffing($first, $date, false);
    }
    $html = '';
    if ($showShiftNames) {
        $times = implode(' / ', array_map(fn($s) => $e($s['start_time'] . '–' . $s['end_time']), $shiftsInBlock));
        $html .= '<div class="gruppe"><strong>⊟ ' . $e($first['group_name'] ?: $first['name']) . '</strong> <span class="zeit">' . $times . '</span></div>';
    }
    foreach ($shiftsInBlock as $shift) {
        $html .= '<div class="variante">' . ($showShiftNames ? $e($shift['name']) . ' ' : '') . $time($shift) . '</div>';
        $html .= $staffing($shift, $date, true);
    }
    return $html;
};

$html = ExportHtml::begin($data, t('exports.title', ['week' => $data->week(), 'year' => $data->year()]), $css);
$html .= ExportHtml::weekNotes($notes);

foreach ($data->days() as $index => $day) {
    $date = $day['date'];
    $html .= '<h2>' . $day['weekday_name'] . ', ' . $day['date_formatted'] . ExportHtml::dayBadges($holidays, $companyHolidays, $date) . '</h2>';
    $html .= ExportHtml::dayNotes($notes, $date);

    $shiftsOfDay = array_values(array_filter($shifts, fn($s) => (int)$s['weekday'] === $day['weekday']));
    if (!$shiftsOfDay) {
        $html .= '<p class="empty">' . t('exports.no_shifts_defined') . '</p>';
        continue;
    }

    // Hourly grid from the shift times of the day; night shifts reach until midnight
    $firstHour = 24;
    $lastHour = 0;
    foreach ($shiftsOfDay as $s) {
        $startHour = (int)substr($s['start_time'], 0, 2);
        [$h, $m] = array_map('intval', explode(':', $s['end_time']));
        $endHour = $m > 0 ? $h + 1 : $h;
        if ($endHour <= $startHour) {
            $endHour = 24;
        }
        $firstHour = min($firstHour, $startHour);
        $lastHour = max($lastHour, $endHour);
    }
    if ($firstHour >= $lastHour) {
        [$firstHour, $lastHour] = [6, 22];
    }
    if ($lastHour - $firstHour < 4) {
        [$firstHour, $lastHour] = [max(0, $firstHour - 1), min(24, $lastHour + 1)];
    }
    $columns = $lastHour - $firstHour;
    $startColumn = fn(string $start) => max(0, min($columns - 1, (int)substr($start, 0, 2) - $firstHour));
    $endColumn = function (string $end, string $start) use ($firstHour, $columns): int {
        [$h, $m] = array_map('intval', explode(':', $end));
        $column = ($m === 0 ? $h - 1 : $h) - $firstHour;
        // Past midnight: until the end of the grid
        if ($h <= (int)substr($start, 0, 2) && $h < 12) {
            $column = $columns - 1;
        }
        return max(0, min($columns - 1, $column));
    };

    $html .= '<table><thead><tr><th class="spalte-bereich" rowspan="2">' . t('exports.area') . '</th>';
    foreach ([[t('exports.period_early'), 0, 10], [t('exports.period_midday'), 10, 13], [t('exports.period_late'), 13, 18], [t('exports.period_evening'), 18, 22], [t('exports.period_night'), 22, 24]] as [$label, $from, $to]) {
        $span = min($to, $lastHour) - max($from, $firstHour);
        if ($span > 0) {
            $html .= '<th class="zeitraum-kopf" colspan="' . $span . '">' . $label . '</th>';
        }
    }
    $html .= '</tr><tr>';
    for ($h = $firstHour; $h < $lastHour; $h++) {
        $html .= '<th class="stunde">' . $h . '</th>';
    }
    $html .= '</tr></thead><tbody>';

    foreach ($areas as $area) {
        $inArea = array_values(array_filter($shiftsOfDay, fn($s) => (string)$s['area_id'] === (string)$area['id']));
        if (!$inArea) {
            continue;
        }
        // One row per single shift and per shift group
        $blocks = [];
        foreach ($inArea as $shift) {
            $blocks[!empty($shift['group_id']) ? 'g' . $shift['group_id'] : 's' . $shift['id']][] = $shift;
        }
        $colorClass = $showColors ? ' ' . ExportHtml::styleClass('border-left: 4px solid ' . color_from_input($area['color']) . ';') : '';
        $row = 0;
        foreach ($blocks as $shiftsInBlock) {
            $from = min(array_column($shiftsInBlock, 'start_time'));
            $to = max(array_column($shiftsInBlock, 'end_time'));
            $start = $startColumn($from);
            $end = $endColumn($to, $from);
            $html .= '<tr>';
            if ($row++ === 0) {
                $html .= '<td class="bereich-name' . $colorClass . '"' . (count($blocks) > 1 ? ' rowspan="' . count($blocks) . '"' : '') . '>' . $e($area['name']) . '</td>';
            }
            if ($start > 0) {
                $html .= '<td colspan="' . $start . '"></td>';
            }
            $width = $end - $start + 1;
            $html .= '<td class="block"' . ($width > 1 ? ' colspan="' . $width . '"' : '') . '>' . $block($shiftsInBlock, $date) . '</td>';
            if ($columns - $end - 1 > 0) {
                $html .= '<td colspan="' . ($columns - $end - 1) . '"></td>';
            }
            $html .= '</tr>';
        }
    }
    $html .= '</tbody></table>';

    if ($index < 6) {
        $html .= '<div class="page-break"></div>';
    }
}

echo $html . ExportHtml::end();
