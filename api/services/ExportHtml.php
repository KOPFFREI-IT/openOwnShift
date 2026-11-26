<?php
/**
 * Shared building blocks of the print views (exports/): page frame with
 * heading, notes and events, badges for public and company holidays. The
 * pages deliver print-ready HTML; the PDF is made in the browser.
 */
final class ExportHtml {
    private const NOTES_CSS = '
        .wochennotiz-banner { background: linear-gradient(135deg, #fef3c7 0%, #fde68a 100%); border: 1px solid #f59e0b; border-radius: 6px; padding: 10px 14px; margin-bottom: 16px; }
        .wochennotiz-banner h4 { margin: 0 0 4px 0; color: #92400e; font-size: 10pt; }
        .wochennotiz-banner p { margin: 0; color: #78350f; font-size: 9pt; }
        .tagesnotiz { background: #fef3c720; border-left: 3px solid #f59e0b; padding: 6px 10px; border-radius: 4px; margin-bottom: 8px; font-size: 9pt; }
        .tagesnotiz h4 { margin: 0; color: #78350f; font-size: 9pt; }
        .tagesnotiz p { margin: 4px 0 0 0; color: #92400e; font-size: 8pt; }
        .event { background: linear-gradient(135deg, #ede9fe 0%, #ddd6fe 100%); border-left: 3px solid #8b5cf6; padding: 6px 10px; border-radius: 4px; margin-bottom: 8px; font-size: 9pt; }
        .event h4 { margin: 0; color: #5b21b6; font-size: 9pt; }
        .event p { margin: 4px 0 0 0; color: #7c3aed; font-size: 8pt; }
        .event-meta { font-size: 8pt; color: #6d28d9; }
        .tag-hinweis { color: #fff; padding: 2px 8px; border-radius: 4px; font-size: 0.7em; font-weight: 600; }
        .tag-hinweis.feiertag { background: #dc2626; }
        .tag-hinweis.betriebsferien { background: #f97316; }
    ';

    /** Generated classes for dynamic values (declarations => class name), written at the end of the page */
    private static array $styles = [];
    private static ?string $nonce = null;

    /**
     * Nonce of this page's style blocks: the export sends its own Content-Security-Policy
     * that allows exactly these blocks and no style attributes (see ExportController::html).
     */
    public static function nonce(): string {
        return self::$nonce ??= base64_encode(random_bytes(16));
    }

    /**
     * Class for a declaration block with dynamic values (area colors, positions in the
     * timeline). Only pass validated values: colors through color_from_input(), numbers.
     */
    public static function styleClass(string $declarations): string {
        $declarations = trim($declarations);
        return self::$styles[$declarations] ??= 's' . count(self::$styles);
    }

    public static function e(?string $text): string {
        return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
    }

    /** Start of the page with styles, heading and the dates of the week */
    public static function begin(ExportData $data, string $title, string $css): string {
        self::$styles = [];
        return '<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <title>' . self::e($title) . '</title>
    <style nonce="' . self::nonce() . '">' . $css . self::NOTES_CSS . '
        .zeitraum { text-align: center; color: #64748b; margin-bottom: 20px; }
    </style>
</head>
<body>
<h1>' . self::e($title) . '</h1>
<p class="zeitraum">' . $data->days()[0]['date_formatted'] . ' - ' . $data->days()[6]['date_formatted'] . '</p>
';
    }

    /** End of the page with the print dialog (the page is served at api.php/export/{type}/{year}/{week}) */
    public static function end(): string {
        $rules = '';
        foreach (self::$styles as $declarations => $class) {
            $rules .= ".$class { $declarations }\n";
        }
        return ($rules !== '' ? '<style nonce="' . self::nonce() . '">' . $rules . '</style>' : '')
            . '<script src="../../../../js/seiten/drucken.js"></script></body></html>';
    }

    /** Week notes as a banner above the plan */
    public static function weekNotes(array $notes): string {
        $weekNotes = array_filter($notes, fn($n) => $n['kind'] === 'week_note');
        if (!$weekNotes) {
            return '';
        }
        $html = '<div class="wochennotiz-banner">';
        foreach ($weekNotes as $note) {
            $html .= '<h4>' . self::e($note['title']) . '</h4>';
            if (!empty($note['body'])) {
                $html .= '<p>' . self::e($note['body']) . '</p>';
            }
        }
        return $html . '</div>';
    }

    /** Day notes and events of a day */
    public static function dayNotes(array $notes, string $date): string {
        $html = '';
        foreach ($notes as $note) {
            if ($note['date'] !== $date || !in_array($note['kind'], ['day_note', 'event'], true)) {
                continue;
            }
            if ($note['kind'] === 'day_note') {
                $html .= '<div class="tagesnotiz"><h4>' . self::e($note['title']) . '</h4>'
                    . (!empty($note['body']) ? '<p>' . self::e($note['body']) . '</p>' : '')
                    . '</div>';
                continue;
            }
            $details = [];
            if (!empty($note['event_start_time'])) {
                $details[] = '🕐 ' . self::e($note['event_start_time']) . (!empty($note['event_end_time']) ? ' - ' . self::e($note['event_end_time']) : '');
            }
            if (!empty($note['event_location'])) {
                $details[] = '📍 ' . self::e($note['event_location']);
            }
            $html .= '<div class="event"><h4>🎉 ' . self::e($note['title']) . '</h4>'
                . ($details ? '<p class="event-meta">' . implode(' | ', $details) . '</p>' : '')
                . (!empty($note['body']) ? '<p>' . self::e($note['body']) . '</p>' : '')
                . '</div>';
        }
        return $html;
    }

    /**
     * Badges for a public holiday and company holidays on a day
     *
     * @param array<string, array<string, mixed>> $holidays
     * @param array<string, string> $companyHolidays
     */
    public static function dayBadges(array $holidays, array $companyHolidays, string $date, bool $short = false): string {
        $html = '';
        if (isset($holidays[$date])) {
            $name = $holidays[$date]['name'];
            if (!empty($holidays[$date]['half_day'])) {
                $name = $short ? t('exports.holiday_half_day_short', ['name' => $name]) : t('exports.holiday_half_day', ['name' => $name]);
            }
            $html .= ' <span class="tag-hinweis feiertag">' . self::e($name) . '</span>';
        }
        if (isset($companyHolidays[$date])) {
            $html .= ' <span class="tag-hinweis betriebsferien">' . self::e($companyHolidays[$date]) . '</span>';
        }
        return $html;
    }

    /** Breaks of a shift as text ("10:00-10:30, 12:00-12:15"), empty without breaks */
    public static function breaks(array $shift): string {
        return implode(', ', array_map(fn($p) => $p['start_time'] . '-' . $p['end_time'], $shift['breaks']));
    }

    /** Hours with a decimal comma and one decimal place */
    public static function hours(float $hours): string {
        return number_format($hours, 1, ',', '.');
    }
}
