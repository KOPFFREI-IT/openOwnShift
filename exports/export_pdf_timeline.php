<?php
/**
 * Print view "timeline": one timeline per day, shifts as bars by start and
 * duration, simultaneous shifts stacked. Included by
 * ExportController::exportTimeline.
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
    * { box-sizing: border-box; }
    body { font-family: Arial, sans-serif; font-size: 9pt; }
    h1 { text-align: center; font-size: 18pt; margin-bottom: 5px; }
    h2 { font-size: 12pt; margin-top: 10px; margin-bottom: 4px; background: #2563eb; color: white; padding: 6px 8px; }
    .timeline-container { margin-bottom: 10px; page-break-inside: avoid; }
    .day-section { page-break-inside: avoid; page-break-after: auto; }
    .timeline-ruler { display: flex; margin-bottom: 3px; height: 18px; position: relative; border: 1px solid #cbd5e1; border-bottom: 2px solid #64748b; }
    .ruler-spacer { width: 90px; background: #f8fafc; border-right: 2px solid #cbd5e1; flex-shrink: 0; }
    .ruler-content { flex: 1; position: relative; background: linear-gradient(to right, #f8fafc 0%, #f1f5f9 100%); }
    .time-marker { position: absolute; bottom: 0; font-size: 6pt; color: #475569; transform: translateX(-50%); }
    .time-marker::before { content: ""; position: absolute; bottom: 100%; left: 50%; width: 1px; height: 6px; background: #94a3b8; }
    .timeline-row { display: flex; border: 1px solid #cbd5e1; border-top: none; min-height: 30px; page-break-inside: avoid; position: relative; }
    .bereich-label { width: 90px; flex-shrink: 0; background: #f8fafc; font-weight: bold; padding: 4px 6px; border-right: 2px solid #cbd5e1; display: flex; align-items: center; font-size: 8pt; hyphens: auto; overflow-wrap: anywhere; }
    .timeline-content { flex: 1; position: relative; min-height: 30px; background: white; }
    .timeline-slot { position: absolute; background: #f1f5f9; border: 1px solid #94a3b8; border-left: 3px solid #3b82f6; border-radius: 3px; padding: 3px 5px; font-size: 7pt; box-shadow: 0 1px 2px rgba(0,0,0,0.08); overflow: hidden; white-space: nowrap; text-overflow: ellipsis; height: 20px; line-height: 14px; }
    .timeline-slot.gruppe { border-left-style: double; }
    .slot-content { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 7pt; }
    .slot-name { font-weight: 600; color: #1e293b; }
    .slot-time { color: #64748b; margin-right: 6px; }
    .slot-lead { background: #dbeafe; padding: 1px 3px; border-radius: 2px; margin-right: 4px; font-size: 6pt; }
    .slot-lead-missing { background: #fee2e2; color: #dc2626; padding: 1px 3px; border-radius: 2px; margin-right: 4px; font-size: 6pt; }
    .slot-ma { color: #475569; }
    .empty-slot { color: #94a3b8; font-style: italic; font-size: 7pt; }
    .page-break { page-break-after: always; }
    .empty-day { color: #94a3b8; font-style: italic; padding: 10px; }
';

/** Start and end in minutes; night shifts end on the next day (past 24:00) */
$minutes = function (array $shift): array {
    $toMinutes = fn(string $time) => (int)substr($time, 0, 2) * 60 + (int)substr($time, 3, 2);
    $start = $toMinutes($shift['start_time']);
    $end = $toMinutes($shift['end_time']);
    return [$start, $end <= $start ? $end + 24 * 60 : $end];
};

$html = ExportHtml::begin($data, t('exports.title_timeline', ['week' => $data->week(), 'year' => $data->year()]), $css);
$html .= ExportHtml::weekNotes($notes);

foreach ($data->days() as $index => $day) {
    $date = $day['date'];
    $html .= '<div class="day-section">';
    $html .= '<h2>' . $day['weekday_name'] . ', ' . $day['date_formatted'] . ExportHtml::dayBadges($holidays, $companyHolidays, $date) . '</h2>';
    $html .= ExportHtml::dayNotes($notes, $date);

    $shiftsOfDay = array_values(array_filter($shifts, fn($s) => (int)$s['weekday'] === $day['weekday']));
    if (!$shiftsOfDay) {
        $html .= '<p class="empty-day">' . t('exports.no_shifts_defined') . '</p></div>';
        continue;
    }

    // Timeline from the full hour before the first until after the last shift (also past midnight)
    $times = array_map($minutes, $shiftsOfDay);
    $startHour = intdiv(min(array_column($times, 0)), 60);
    $endHour = (int)ceil(max(array_column($times, 1)) / 60);
    $range = max(1, ($endHour - $startHour) * 60);
    $percent = fn(int $min) => max(0, min(100, ($min - $startHour * 60) / $range * 100));

    $html .= '<div class="timeline-container"><div class="timeline-ruler"><div class="ruler-spacer"></div><div class="ruler-content">';
    for ($hour = $startHour; $hour <= $endHour; $hour++) {
        $html .= '<div class="time-marker ' . ExportHtml::styleClass('left: ' . $percent($hour * 60) . '%;') . '">' . sprintf('%02d:00', $hour % 24) . '</div>';
    }
    $html .= '</div></div>';

    foreach ($areas as $area) {
        $inArea = array_values(array_filter($shiftsOfDay, fn($s) => (string)$s['area_id'] === (string)$area['id']));
        if (!$inArea) {
            continue;
        }
        $color = $showColors ? color_from_input($area['color']) : '#3b82f6';

        // Every shift goes into the first level where it overlaps no other
        $levels = [];
        $bars = '';
        foreach ($inArea as $shift) {
            [$start, $end] = $minutes($shift);
            $level = 0;
            while (array_filter($levels[$level] ?? [], fn($b) => $start < $b[1] && $b[0] < $end)) {
                $level++;
            }
            $levels[$level][] = [$start, $end];

            $sid = (string)$shift['id'];
            $time = $e($shift['start_time'] . '-' . $shift['end_time']);
            $content = '<span class="slot-time">' . $time . '</span>';
            if ($showShiftNames) {
                $content .= '<span class="slot-name">' . (!empty($shift['group_id']) ? '⊟ ' : '') . $e($shift['name']) . '</span> ';
            }
            if ($shift['needs_lead']) {
                $content .= isset($lead[$date][$sid])
                    ? '<span class="slot-lead">' . $e($leadLabels['short']) . ': ' . $e($lead[$date][$sid]['name']) . '</span> '
                    : '<span class="slot-lead-missing">!' . $e($leadLabels['short']) . '</span> ';
            }
            $people = array_column($team[$date][$sid] ?? [], 'name');
            if ($people) {
                $content .= '<span class="slot-ma">' . $e(t('exports.staff', ['names' => implode(', ', $people)])) . '</span>';
            } elseif ((int)$shift['required_staff'] > 0) {
                $content .= '<span class="empty-slot">-</span>';
            }

            $width = max(0.5, min(100, ($end - $start) / $range * 100));
            $bars .= '<div class="timeline-slot' . (!empty($shift['group_id']) ? ' gruppe' : '') . ' '
                . ExportHtml::styleClass('left: ' . $percent($start) . '%; width: ' . $width . '%; top: ' . ($level * 26 + 2) . 'px; border-left-color: ' . $color . ';') . '"'
                . ' title="' . $e($shift['name']) . ' (' . $time . ')"><div class="slot-content">' . $content . '</div></div>';
        }

        $height = count($levels) * 26 + 4;
        $height = ExportHtml::styleClass('min-height: ' . $height . 'px;');
        $html .= '<div class="timeline-row ' . $height . '">'
            . '<div class="bereich-label">' . $e($area['name']) . '</div>'
            . '<div class="timeline-content ' . $height . '">' . $bars . '</div></div>';
    }

    $html .= '</div></div>';
    if ($index < 6) {
        $html .= '<div class="page-break"></div>';
    }
}

echo $html . ExportHtml::end();
