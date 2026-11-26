<?php
/**
 * Settings of all sections in the table settings (section, key, value). The
 * schema names each key's validation rule and default; a key without a stored
 * value uses its default. Reading, validating and saving happen only here.
 *
 * Rules: 'bool' (0/1), number range ['min' => .., 'max' => ..], list of allowed
 * values, 'weekdays' (comma separated), ['text' => max length], 'email' (empty
 * or valid), 'color' (#RRGGBB), 'time' (HH:MM or empty), 'clock' (HH:MM, required),
 * 'date' (YYYY-MM-DD or empty), 'pin' (empty or 6 to 8 digits), 'url' (empty or
 * http(s) address up to 500 characters, without spaces, query or fragment), 'secret' (text, never returned).
 */
class Settings {
    private const STATES = ['', 'BW', 'BY', 'BE', 'BB', 'HB', 'HH', 'HE', 'MV', 'NI', 'NW', 'RP', 'SL', 'SN', 'ST', 'SH', 'TH'];

    /** section => key => [rule, default] */
    public const SCHEMA = [
        'general' => [
            'app_name' => [['text' => 50], 'OwnShift'],
            'app_logo' => [['text' => 500], ''],
            'primary_color' => ['color', '#3b82f6'],
            // Base URL for links in mails; empty = taken from the next admin
            // sign-in (Auth::rememberAppUrl)
            'app_url' => ['url', ''],
            // Where the source code of this installation is published (AGPL section 13);
            // the default is the unchanged openOwnShift. Whoever offers a changed
            // version over a network enters its address. Empty = no source link
            'source_url' => [['text' => 500], 'https://github.com/KOPFFREI-IT/openOwnShift'],
            'session_lifetime' => [['min' => 300, 'max' => 604800], '28800'],
            'session_idle_timeout' => [['min' => 0, 'max' => 86400], '0'],
            'password_min_length' => [['min' => 6, 'max' => 128], '8'],
            'max_login_attempts' => [['min' => 1, 'max' => 100], '5'],
            'lockout_duration' => [['min' => 60, 'max' => 86400], '900'],
            'breaks_check' => ['bool', '1'],
            'break_after_6h' => [['min' => 0, 'max' => 120], '30'],
            'break_after_9h' => [['min' => 0, 'max' => 120], '45'],
            'rest_period_check' => ['bool', '1'],
            'rest_period_hours' => [['min' => 8, 'max' => 24], '11'],
            'max_daily_hours_check' => ['bool', '1'],
            'max_daily_hours' => [['min' => 6, 'max' => 12], '10'],
            'max_weekly_hours_check' => ['bool', '1'],
            'max_weekly_hours' => [['min' => 35, 'max' => 60], '48'],
            'auto_send_invitation_email' => ['bool', '1'],
            'audit_log_enabled' => ['bool', '1'],
            'audit_log_retention_months' => [['min' => 6, 'max' => 120], '36'],
            'audit_log_purged_on' => ['date', ''],
            // Data retention period; older data triggers the cleanup reminder
            'data_retention_months' => [['min' => 6, 'max' => 120], '24'],
            'lead_label_singular' => [['text' => 50], 'Schichtleitung'],
            'lead_label_short' => [['text' => 20], 'SL'],
            'lead_label_plural' => [['text' => 50], 'Schichtleitungen'],
            // Simple mode hides leave, reports, rules, communication, shift lead
            // and qualifications in the interface
            'simple_mode' => ['bool', '0'],
            // Setup wizard completed once; not offered again afterwards
            'setup_completed' => ['bool', '0'],
            // SHA-256 of the secret part of the team link (Auth::tokenHash); empty = disabled
            'team_link_token' => [['text' => 64], ''],
        ],
        'display' => [
            'pin' => ['pin', ''],
            'allowed_ips' => [['text' => 1000], ''],
            'refresh_interval' => [['min' => 60, 'max' => 3600], '300'],
            'theme' => [['auto', 'light', 'dark'], 'auto'],
            'default_mode' => [['in_house', 'today', 'week'], 'in_house'],
            'rotation_interval' => [['min' => 0, 'max' => 3600], '0'],
            'auto_scroll' => ['bool', '1'],
            'scroll_speed' => [['min' => 10, 'max' => 200], '50'],
            'scroll_pause' => [['min' => 1, 'max' => 30], '3'],
            'widget_clock' => ['bool', '1'],
            'widget_date' => ['bool', '1'],
            'widget_birthdays' => ['bool', '1'],
            'widget_holiday_countdown' => ['bool', '1'],
            'widget_absences' => ['bool', '1'],
            'absences_mode' => [['names_only', 'with_type', 'off'], 'names_only'],
        ],
        'leave' => [
            'auto_approve' => ['bool', '0'],
            'auto_approve_only_with_allowance' => ['bool', '1'],
            'auto_approve_only_without_shift' => ['bool', '1'],
            'request_deadline_enabled' => ['bool', '0'],
            'request_deadline_month' => [['min' => 1, 'max' => 12], '11'],
            'request_deadline_day' => [['min' => 1, 'max' => 31], '1'],
            'default_annual_days' => [['min' => 0, 'max' => 365], '30'],
            'mail_on_request' => ['bool', '1'],
            'mail_on_approval' => ['bool', '1'],
            'mail_on_rejection' => ['bool', '1'],
            'mail_on_cancellation' => ['bool', '1'],
            'employee_cancellation' => [['request', 'none'], 'request'],
            'cancellation_deadline_days' => [['min' => 0, 'max' => 365], '0'],
            'employees_see_team_calendar' => ['bool', '1'],
            'carry_over_mode' => [['expire', 'manual'], 'expire'],
            'carry_over_expiry_months' => [['min' => 1, 'max' => 12], '3'],
            'part_time_pro_rata' => ['bool', '1'],
            'counted_weekdays' => ['weekdays', '1,2,3,4,5'],
            // Who may decide their own requests and change their own leave account (SelfApproval)
            'self_approval' => [['admins', 'nobody', 'all'], 'admins'],
        ],
        'portal' => [
            'show_absences' => ['bool', '1'],
            'past_weeks_limit' => [['min' => 1, 'max' => 12], '3'],
            'show_colleagues' => ['bool', '1'],
            'show_lead' => ['bool', '1'],
            'mail_on_release_default' => ['bool', '0'],
            // Portal: whole released schedule or only the employee's own areas
            'plan_visibility' => [['all', 'own_areas'], 'all'],
            'announcement_archive_months' => [['1', '3', '6', '12', '24'], '6'],
        ],
        'mail' => [
            'enabled' => ['bool', '0'],
            'host' => [['text' => 255], ''],
            'port' => [['min' => 1, 'max' => 65535], '587'],
            'encryption' => [['tls', 'ssl', 'none'], 'tls'],
            'username' => [['text' => 255], ''],
            // encrypted (EmailService::encryptPassword)
            'password' => ['secret', ''],
            'from_email' => ['email', ''],
            'from_name' => [['text' => 100], ''],
            'notify_leave' => ['email', ''],
            'notify_schedule' => ['email', ''],
        ],
        'shifts' => [
            // Detection of weekend and night shifts
            'special_shifts_enabled' => ['bool', '1'],
            'weekend_saturday' => ['bool', '1'],
            // empty = all of Saturday
            'weekend_saturday_from' => ['time', ''],
            'weekend_sunday' => ['bool', '1'],
            'night_starts_after' => ['time', '20:00'],
            'night_ends_before' => ['time', '06:00'],
            'work_on_holidays' => ['bool', '1'],
            'holidays_reduce_target' => ['bool', '0'],
            'state' => [self::STATES, ''],
            // Start of the free half of a half public holiday (24.12., 31.12.)
            'half_holiday_free_from' => ['clock', '12:00'],
        ],
    ];

    /**
     * All settings of a section, missing ones with their default
     *
     * @return array<string, string>
     */
    public static function all(PDO $db, string $section): array {
        $values = array_map(fn(array $s) => $s[1], self::schema($section));
        foreach (self::stored($db, $section) as $key => $value) {
            if (isset($values[$key]) && $value !== null) {
                $values[$key] = (string)$value;
            }
        }
        return $values;
    }

    public static function get(PDO $db, string $section, string $key): string {
        return self::all($db, $section)[$key] ?? throw new InvalidArgumentException(t('settings.unknown_key', ['key' => $key]));
    }

    public static function enabled(PDO $db, string $section, string $key): bool {
        return self::get($db, $section, $key) === '1';
    }

    /** Like all(), secret values only as "set" (********) or empty */
    public static function forDisplay(PDO $db, string $section): array {
        $values = self::all($db, $section);
        foreach (self::schema($section) as $key => [$rule]) {
            if ($rule === 'secret') {
                $values[$key] = $values[$key] !== '' ? '********' : '';
            }
        }
        return $values;
    }

    /**
     * Validates and saves values. Unknown keys (or keys outside $allowed) and
     * invalid values are rejected without saving anything.
     *
     * @param array<string, mixed> $values
     * @param list<string>|null $allowed only these keys (null: all of the section)
     * @return array<string, string> saved values for the audit log, secrets masked
     * @throws InvalidArgumentException
     */
    public static function save(PDO $db, string $section, array $values, ?array $allowed = null): array {
        $schema = self::schema($section);
        $checked = self::check($section, $values, $allowed);
        $stmt = $db->prepare("
            INSERT INTO settings (section, key, value, updated_at) VALUES (?, ?, ?, datetime('now'))
            ON CONFLICT (section, key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at
        ");
        foreach ($checked as $key => $value) {
            $stmt->execute([$section, $key, $value]);
        }
        foreach ($checked as $key => $value) {
            if ($schema[$key][0] === 'secret') {
                $checked[$key] = $value !== '' ? '********' : '';
            }
        }
        return $checked;
    }

    /**
     * Validates values without saving them (see save)
     *
     * @param array<string, mixed> $values
     * @param list<string>|null $allowed
     * @return array<string, string> normalized values
     * @throws InvalidArgumentException
     */
    public static function check(string $section, array $values, ?array $allowed = null): array {
        $schema = self::schema($section);
        $checked = [];
        foreach ($values as $key => $value) {
            if (!isset($schema[$key]) || ($allowed !== null && !in_array($key, $allowed, true))) {
                throw new InvalidArgumentException(t('settings.unknown_key', ['key' => $key]));
            }
            $checked[$key] = self::validate($schema[$key][0], $key, $value);
        }
        return $checked;
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    private static function schema(string $section): array {
        return self::SCHEMA[$section] ?? throw new InvalidArgumentException(t('settings.unknown_section', ['section' => $section]));
    }

    /** @return array<string, ?string> */
    private static function stored(PDO $db, string $section): array {
        $stmt = $db->prepare("SELECT key, value FROM settings WHERE section = ?");
        $stmt->execute([$section]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Validated, normalized value @throws InvalidArgumentException */
    private static function validate(mixed $rule, string $key, mixed $value): string {
        $invalid = fn(string $expected) => new InvalidArgumentException(t('settings.value_invalid', ['key' => $key, 'expected' => $expected]));
        if ($value !== null && !is_scalar($value)) {
            throw $invalid(t('settings.expected_single'));
        }
        $value = is_bool($value) ? ($value ? '1' : '0') : trim((string)($value ?? ''));

        if (is_array($rule) && isset($rule['min'])) {
            if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $rule['min'], 'max_range' => $rule['max']]]) === false) {
                throw $invalid(t('settings.expected_int', ['min' => $rule['min'], 'max' => $rule['max']]));
            }
            return (string)(int)$value;
        }
        if (is_array($rule) && isset($rule['text'])) {
            if (mb_strlen($value) > $rule['text']) {
                throw $invalid(t('settings.expected_max_length', ['max' => $rule['text']]));
            }
            return $value;
        }
        if (is_array($rule)) {
            if (!in_array($value, $rule, true)) {
                throw $invalid(t('settings.expected_one_of', ['values' => implode(', ', array_map(fn($v) => $v === '' ? t('settings.empty_value') : $v, $rule))]));
            }
            return $value;
        }
        $valid = match ($rule) {
            'bool' => in_array($value, ['0', '1'], true),
            'weekdays' => $value !== '' && weekdays_from_input($value) !== null,
            'email' => $value === '' || filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1,
            'time' => $value === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1,
            'clock' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1,
            'date' => $value === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1,
            'pin' => $value === '' || preg_match('/^\d{6,8}$/', $value) === 1,
            'url' => $value === '' || (mb_strlen($value) <= 500 && preg_match('#^https?://[^\s/<>"\'?\#]+(/[^\s<>"\'?\#]*)?$#iD', $value) === 1),
            'secret' => true,
            default => throw new LogicException("Unknown validation rule for $key"),
        };
        if (!$valid) {
            throw $invalid(match ($rule) {
                'bool' => t('settings.expected_bool'),
                'weekdays' => t('settings.expected_weekdays'),
                'email' => t('settings.expected_email'),
                'color' => t('settings.expected_color'),
                'time', 'clock' => t('settings.expected_time'),
                'date' => t('settings.expected_date'),
                'url' => t('settings.expected_url'),
                default => t('settings.expected_pin'),
            });
        }
        if ($rule === 'weekdays') {
            return implode(',', weekdays_from_input($value) ?? []);
        }
        return $value;
    }
}
