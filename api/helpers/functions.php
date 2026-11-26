<?php
/**
 * Global helper functions
 */

/**
 * All texts of the current language, key ("<domain>.<name>") => text.
 * The browser gets the same list through public/texte.php.
 *
 * @return array<string, string>
 */
function texts(): array {
    static $texts = null;
    if ($texts === null) {
        $texts = [];
        foreach (glob(__DIR__ . '/../lang/de/*.php') ?: [] as $file) {
            $domain = basename($file, '.php');
            foreach (require $file as $key => $text) {
                $texts["$domain.$key"] = $text;
            }
        }
    }
    return $texts;
}

/** t() for HTML: the text escaped for use in markup and attributes */
function t_html(string $key, array $params = []): string {
    return htmlspecialchars(t($key, $params), ENT_QUOTES, 'UTF-8');
}

/**
 * Text of the user interface for a key, with {name} placeholders replaced.
 * Texts live in api/lang/<language>/<domain>.php (one file per domain, each
 * returning key => text); the key starts with the file name ("areas.not_found").
 * Unknown keys return the key itself, so a missing text is visible but harmless.
 */
function t(string $key, array $params = []): string {
    $texts = texts();
    // In one step: an inserted value that itself looks like {name} stays unchanged
    $replacements = [];
    foreach ($params as $name => $value) {
        $replacements['{' . $name . '}'] = (string)$value;
    }
    return strtr($texts[$key] ?? $key, $replacements);
}

/** Display name of an ISO weekday (1 = Monday … 7 = Sunday); stored data uses the numbers */
function weekday_name(int $weekday): string {
    $names = [1 => 'weekdays.1', 2 => 'weekdays.2', 3 => 'weekdays.3', 4 => 'weekdays.4', 5 => 'weekdays.5', 6 => 'weekdays.6', 7 => 'weekdays.7'];
    return isset($names[$weekday]) ? t($names[$weekday]) : '';
}

/** Short name of an ISO weekday ("Mo") */
function weekday_short_name(int $weekday): string {
    $names = [1 => 'weekdays.short_1', 2 => 'weekdays.short_2', 3 => 'weekdays.short_3', 4 => 'weekdays.short_4',
        5 => 'weekdays.short_5', 6 => 'weekdays.short_6', 7 => 'weekdays.short_7'];
    return isset($names[$weekday]) ? t($names[$weekday]) : '';
}

/**
 * Whether an Origin header is the app's own origin: same scheme (from
 * HTTPS of the request), host and port (from the Host header; default ports
 * 80/443 may be omitted on either side). Host names compare case-insensitively.
 */
function is_same_origin(string $origin, string $host, bool $https): bool {
    if ($origin === '' || $host === '') {
        return false;
    }
    $parts = parse_url($origin);
    $own = parse_url(($https ? 'https' : 'http') . '://' . $host);
    if (!is_array($parts) || !is_array($own) || !isset($parts['scheme'], $parts['host'], $own['host'])
        || isset($parts['path']) || isset($parts['query']) || isset($parts['user']) || isset($own['path'])) {
        return false;
    }
    $defaultPort = fn(string $scheme) => strtolower($scheme) === 'https' ? 443 : 80;
    $scheme = strtolower($parts['scheme']);
    return $scheme === ($https ? 'https' : 'http')
        && strtolower($parts['host']) === strtolower($own['host'])
        && ($parts['port'] ?? $defaultPort($scheme)) === ($own['port'] ?? $defaultPort($scheme));
}

/** ISO weekday (1 = Monday … 7 = Sunday) of a date YYYY-MM-DD */
function iso_weekday(string $date): int {
    return (int)date('N', strtotime($date));
}

/**
 * ISO weekdays from a stored list ("1,3,5"), sorted and without duplicates;
 * an empty value gives an empty list
 *
 * @return list<int>
 */
function weekdays_of(?string $value): array {
    $days = array_filter(array_map('intval', explode(',', (string)$value)), fn(int $d) => $d >= 1 && $d <= 7);
    $days = array_values(array_unique($days));
    sort($days);
    return $days;
}

/**
 * ISO weekdays from input (list of numbers or "1,3,5"); null if a value is
 * not a weekday 1-7
 *
 * @return list<int>|null
 */
function weekdays_from_input(mixed $value): ?array {
    if (is_string($value)) {
        $value = $value === '' ? [] : explode(',', $value);
    }
    if (!is_array($value)) {
        return null;
    }
    $days = [];
    foreach ($value as $day) {
        if (!is_int($day) && !is_string($day)) {
            return null;
        }
        $day = filter_var(is_string($day) ? trim($day) : $day, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);
        if ($day === false) {
            return null;
        }
        $days[$day] = $day;
    }
    ksort($days);
    return array_values($days);
}

/**
 * Value as a quoted CSV cell. If it starts with =, +, -, @ or a control
 * character, a ' is prepended: spreadsheet programs would otherwise run it as
 * a formula (usernames from failed logins, for example, reach the audit log
 * unchecked).
 */
function csv_cell($value): string {
    $text = (string)$value;
    if ($text !== '' && strpbrk($text[0], "=+-@\t\r") !== false) {
        $text = "'" . $text;
    }
    return '"' . str_replace('"', '""', $text) . '"';
}



/**
 * Duration of a shift in hours from start and end ("HH:MM"). A shift that
 * ends before it starts runs past midnight (22:00-06:00 = 8 h).
 * With the date of the shift the real duration in local time counts: a night
 * shift during the change to or from daylight saving time is 7 or 9 hours.
 */
function shift_hours(string $start, string $end, ?string $date = null): float {
    [$startHour, $startMinute] = array_map('intval', explode(':', $start) + [1 => 0]);
    [$endHour, $endMinute] = array_map('intval', explode(':', $end) + [1 => 0]);
    $from = $startHour * 60 + $startMinute;
    $to = $endHour * 60 + $endMinute;
    $pastMidnight = $to < $from;
    if ($pastMidnight) {
        $to += 24 * 60;
    }
    if ($date === null || !is_date($date)) {
        return ($to - $from) / 60;
    }
    $begin = (new DateTimeImmutable($date))->setTime($startHour, $startMinute);
    $finish = (new DateTimeImmutable($date))->modify($pastMidnight ? '+1 day' : '+0 days')->setTime($endHour, $endMinute);
    return ($finish->getTimestamp() - $begin->getTimestamp()) / 3600;
}

/** Date ("Y-m-d") of a weekday (1 = Monday) in an ISO calendar week */
function date_of_week(int $year, int $week, int $weekday): string {
    return (new DateTimeImmutable())->setISODate($year, $week, $weekday)->format('Y-m-d');
}

/**
 * Duration of breaks in minutes; a break across midnight (23:45-00:15) counts 30
 *
 * @param array<array{start_time?: ?string, end_time?: ?string}> $breaks
 */
function break_minutes(array $breaks): int {
    $minutes = 0;
    foreach ($breaks as $break) {
        if (!empty($break['start_time']) && !empty($break['end_time'])) {
            $minutes += (int)round(shift_hours($break['start_time'], $break['end_time']) * 60);
        }
    }
    return $minutes;
}

/** Net hours of a shift: gross minus breaks, never negative */
function net_hours(float $gross, float $breakMinutes): float {
    return round(max(0, $gross - $breakMinutes / 60), 2);
}

/**
 * Color from input: only #RGB, #RRGGBB or with alpha, otherwise $default.
 * Colors end up in style attributes; unchecked they would be an XSS vector.
 */
function color_from_input($value, string $default = '#3b82f6'): string {
    $value = is_string($value) ? trim($value) : '';
    return preg_match('/^#[0-9a-fA-F]{3,8}$/', $value) ? $value : $default;
}

/** Number of ISO calendar weeks of a year (52 or 53); 28 December is always in the last one. */
function iso_weeks_in_year(int $year): int {
    return (int)(new DateTimeImmutable("$year-12-28"))->format('W');
}

/** Timestamp from the database (UTC, e.g. CURRENT_TIMESTAMP) in local time "Y-m-d H:i:s" */
function local_time_from_utc(string $utc): string {
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(date_default_timezone_get()))
        ->format('Y-m-d H:i:s');
}

/** Date "YYYY-MM-DD" that exists in the calendar (no 2026-13-45). */
function is_date($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

/** Time "HH:MM" (00:00 to 23:59). */
function is_time($value): bool {
    return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d\z/', $value) === 1;
}

/**
 * List from a query parameter, comma-separated ("a,b") or as an array
 * (area_ids[]=a&area_ids[]=b). Empty entries are dropped; null without entries.
 *
 * @return list<string>|null
 */
function list_from_query($value): ?array {
    $parts = is_array($value) ? array_filter($value, 'is_scalar') : explode(',', is_scalar($value) ? (string)$value : '');
    $list = array_values(array_filter(array_map(fn($part) => trim((string)$part), $parts), fn($part) => $part !== ''));
    return $list ?: null;
}

/**
 * ID chosen by the client (employee, area, absence type): only letters,
 * digits, dot, underscore and hyphen. IDs appear in HTML attributes.
 */
function is_id($value): bool {
    return is_string($value) && preg_match('/^[A-Za-z0-9_.-]{1,64}\z/', $value) === 1;
}

/**
 * Configured labels of the shift lead: singular, short form, plural.
 *
 * @return array{singular: string, short: string, plural: string}
 */
function lead_labels(PDO $db): array {
    $general = Settings::all($db, 'general');
    $defaults = Settings::SCHEMA['general'];
    $labels = [];
    foreach (['singular', 'short', 'plural'] as $form) {
        $value = $general["lead_label_$form"];
        $labels[$form] = $value !== '' ? $value : $defaults["lead_label_$form"][1];
    }
    return $labels;
}

/** Configured label of the shift lead (singular), e.g. "Schichtleitung" or "Teamleitung". */
function lead_label(PDO $db): string {
    return lead_labels($db)['singular'];
}
