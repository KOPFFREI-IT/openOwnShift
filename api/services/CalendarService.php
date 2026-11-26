<?php
/**
 * An employee's calendar: which entries the subscription feed, the week
 * export, the ZIP export and the mail delivery contain. The calendar settings
 * control what is shown (colleagues, shift lead, absences).
 */
class CalendarService {
    private PDO $db;
    /** @var array<string, string>|null */
    private ?array $settings = null;
    private ?string $leadLabel = null;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /** @return array<string, string> calendar settings with defaults */
    public function settings(): array {
        return $this->settings ??= Settings::all($this->db, 'portal');
    }

    /**
     * Calendar of one calendar week (export and mail). $beforeRelease are the
     * areas whose shifts appear even before the release: null all, [] none
     * (only released areas), otherwise the given ones (area manager).
     *
     * @param list<string>|null $beforeRelease
     */
    public function week(string $employeeId, int $year, int $week, ?array $beforeRelease = null): ?IcsCalendar {
        $monday = (new DateTimeImmutable())->setISODate($year, $week);
        return $this->calendar(
            $employeeId,
            $monday->format('Y-m-d'),
            $monday->modify('+6 days')->format('Y-m-d'),
            $beforeRelease,
            false
        );
    }

    /**
     * Subscription feed: released weeks from a few weeks in the past onwards.
     */
    public function feed(string $employeeId): ?IcsCalendar {
        $weeks = max(0, (int)$this->settings()['past_weeks_limit']);
        return $this->calendar(
            $employeeId,
            date('Y-m-d', strtotime("-{$weeks} weeks")),
            date('Y-m-d', strtotime('+1 year')),
            [],
            true
        );
    }

    /**
     * Active employees with an email address who are scheduled in a released
     * area in the week (also only as shift lead): the recipients of the
     * calendar by mail.
     *
     * @return list<array{id: string, name: string, email: string}>
     */
    public function releasedWeekRecipients(int $year, int $week): array {
        $released = WeekReleaseService::sqlReleased('e.year', 'e.week', 'ws.area_id');
        $stmt = $this->db->prepare("
            SELECT id, name, email FROM employees
            WHERE active = 1 AND email IS NOT NULL AND email != ''
            AND id IN (
                SELECT e.employee_id FROM assignments e
                JOIN shifts ws ON ws.id = e.shift_id
                WHERE e.year = :year AND e.week = :week AND $released
            )
            ORDER BY name
        ");
        $stmt->execute([':year' => $year, ':week' => $week]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Employees scheduled in the week (also only as shift lead).
     *
     * @return list<array{id: string, name: string, email: ?string}>
     */
    public function scheduledEmployees(int $year, int $week): array {
        $stmt = $this->db->prepare("
            SELECT id, name, email FROM employees
            WHERE id IN (SELECT employee_id FROM assignments WHERE year = :year AND week = :week)
            ORDER BY name
        ");
        $stmt->execute([':year' => $year, ':week' => $week]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<string>|null $beforeRelease see week() */
    private function calendar(string $employeeId, string $from, string $to, ?array $beforeRelease, bool $feed): ?IcsCalendar {
        $stmt = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            return null;
        }

        $calendar = new IcsCalendar(t('calendar.feed_name', ['name' => $name]), $feed);
        $this->addShifts($calendar, $employeeId, $from, $to, $beforeRelease);
        if ($this->settings()['show_absences'] === '1') {
            $this->addAbsences($calendar, $employeeId, $from, $to);
        }
        $this->addPublicHolidays($calendar, $from, $to);
        $this->addCompanyHolidays($calendar, $employeeId, $from, $to);
        return $calendar;
    }

    /**
     * Shifts as employee and as shift lead.
     *
     * @param list<string>|null $beforeRelease see week()
     */
    private function addShifts(IcsCalendar $calendar, string $employeeId, string $from, string $to, ?array $beforeRelease): void {
        $releaseCondition = '';
        if ($beforeRelease !== null) {
            $releaseCondition = 'AND (' . WeekReleaseService::sqlReleased('e.year', 'e.week', 'ws.area_id')
                . ($beforeRelease ? ' OR ws.area_id IN (' . implode(',', array_map([$this->db, 'quote'], $beforeRelease)) . ')' : '')
                . ')';
        }
        $stmt = $this->db->prepare("
            SELECT e.date, e.as_lead, ws.id AS shift_id, ws.name AS shift_name,
                   ws.start_time, ws.end_time, ws.hours, ws.group_id, b.name AS area_name
            FROM assignments e
            JOIN shifts ws ON ws.id = e.shift_id
            JOIN areas b ON b.id = ws.area_id
            WHERE e.employee_id = :employee AND e.date BETWEEN :from AND :to $releaseCondition
            ORDER BY e.date, ws.start_time, e.as_lead
        ");
        $stmt->execute([':employee' => $employeeId, ':from' => $from, ':to' => $to]);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $settings = $this->settings();
        $done = [];
        foreach ($entries as $s) {
            // As employee and as lead of the same shift: one entry
            $key = $s['date'] . '|' . $s['shift_id'];
            if (isset($done[$key])) {
                continue;
            }
            $done[$key] = true;

            $start = new DateTimeImmutable($s['date'] . ' ' . $s['start_time']);
            $end = new DateTimeImmutable($s['date'] . ' ' . $s['end_time']);
            if ($end <= $start) {
                $end = $end->modify('+1 day'); // across midnight
            }

            $breaks = $this->breaks($s['shift_id']);
            $breakMinutes = array_sum(array_column($breaks, 'minutes'));
            $net = net_hours((float)$s['hours'], $breakMinutes);

            $lines = [
                t('calendar.shift', ['name' => $s['shift_name']]),
                t('calendar.area', ['name' => $s['area_name']]),
                t('calendar.time', ['start' => $s['start_time'], 'end' => $s['end_time'], 'hours' => $net]),
            ];
            if ($breaks) {
                $lines[] = t('calendar.breaks', ['breaks' => implode(', ', array_column($breaks, 'text')), 'minutes' => $breakMinutes]);
            }
            if ($s['as_lead']) {
                $lines[] = t('calendar.function', ['role' => $this->leadLabel()]);
            } elseif ($settings['show_lead'] === '1' && ($lead = $this->lead($s['shift_id'], $s['date']))) {
                $lines[] = $this->leadLabel() . ': ' . $lead;
            }
            if ($settings['show_colleagues'] === '1') {
                $colleagues = $this->colleagues($s['shift_id'], $s['group_id'], $s['date'], $employeeId);
                if ($colleagues) {
                    $lines[] = t('calendar.colleagues', ['names' => implode(', ', $colleagues)]);
                }
            }

            // The UID prefixes stay unchanged so subscribed calendars keep their entries
            $calendar->event(
                md5("schicht|{$s['date']}|{$s['shift_id']}|{$employeeId}") . '@ownshift',
                $start,
                $end,
                $s['shift_name'] . ' - ' . $s['area_name'],
                implode("\n", $lines),
                $s['area_name'],
                t('calendar.reminder', ['name' => $s['shift_name']])
            );
        }
    }

    /** @return list<array{text: string, minutes: int}> */
    private function breaks(string $shiftId): array {
        $stmt = $this->db->prepare("SELECT start_time, end_time FROM shift_breaks WHERE shift_id = ? ORDER BY start_time");
        $stmt->execute([$shiftId]);
        $breaks = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $breaks[] = ['text' => $p['start_time'] . '-' . $p['end_time'], 'minutes' => break_minutes([$p])];
        }
        return $breaks;
    }

    private function lead(string $shiftId, string $date): ?string {
        $stmt = $this->db->prepare("
            SELECT m.name FROM assignments da
            JOIN employees m ON m.id = da.employee_id
            WHERE da.as_lead = 1 AND da.shift_id = ? AND da.date = ?
            LIMIT 1
        ");
        $stmt->execute([$shiftId, $date]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : (string)$name;
    }

    /**
     * Colleagues on the same shift; for shift groups also from the other variants.
     *
     * @return list<string>
     */
    private function colleagues(string $shiftId, ?string $groupId, string $date, string $employeeId): array {
        $stmt = $this->db->prepare("
            SELECT DISTINCT m.name
            FROM assignments d
            JOIN shifts ws ON ws.id = d.shift_id
            JOIN employees m ON m.id = d.employee_id
            WHERE d.as_lead = 0 AND d.date = :date AND d.employee_id != :employee
              AND (d.shift_id = :shift OR (:group IS NOT NULL AND :group != '' AND ws.group_id = :group))
              -- The shift's lead is listed under the lead line, not among the colleagues
              AND NOT EXISTS (SELECT 1 FROM assignments da
                              WHERE da.as_lead = 1 AND da.shift_id = d.shift_id AND da.date = d.date AND da.employee_id = d.employee_id)
            ORDER BY m.name
        ");
        $stmt->execute([':date' => $date, ':employee' => $employeeId, ':shift' => $shiftId, ':group' => $groupId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function leadLabel(): string {
        if ($this->leadLabel === null) {
            $this->leadLabel = lead_label($this->db);
        }
        return $this->leadLabel;
    }

    /**
     * Effective absences, with their type only: notes may be confidential and
     * subscription feeds often end up with external calendar services.
     */
    private function addAbsences(IcsCalendar $calendar, string $employeeId, string $from, string $to): void {
        $effective = AbsenceStatus::sqlEffective();
        $stmt = $this->db->prepare("
            SELECT a.id, a.start_date, a.end_date, at.name AS type_name
            FROM absences a
            JOIN absence_types at ON at.id = a.type_id
            WHERE a.employee_id = ? AND a.end_date >= ? AND a.start_date <= ? AND {$effective}
            ORDER BY a.start_date
        ");
        $stmt->execute([$employeeId, $from, $to]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $calendar->allDay("abwesenheit-{$a['id']}@ownshift", $a['start_date'], $a['end_date'], $a['type_name']);
        }
    }

    private function addPublicHolidays(IcsCalendar $calendar, string $from, string $to): void {
        foreach ((new PublicHolidayService($this->db))->inRange($from, $to) as $date => $holiday) {
            $title = $holiday['half_day'] ? t('calendar.holiday_half_day', ['name' => $holiday['name']]) : $holiday['name'];
            $calendar->allDay("feiertag-{$date}@ownshift", $date, $date, $title);
        }
    }

    private function addCompanyHolidays(IcsCalendar $calendar, string $employeeId, string $from, string $to): void {
        $stmt = $this->db->prepare("
            SELECT bf.id, bf.label, bf.start_date, bf.end_date
            FROM company_holidays bf
            WHERE bf.start_date <= ? AND bf.end_date >= ?
              AND (bf.applies_to_all = 1 OR EXISTS (
                  SELECT 1 FROM company_holiday_employees bfm
                  WHERE bfm.company_holiday_id = bf.id AND bfm.employee_id = ?
              ))
            ORDER BY bf.start_date
        ");
        $stmt->execute([$to, $from, $employeeId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $bf) {
            $calendar->allDay(
                "betriebsferien-{$bf['id']}@ownshift",
                $bf['start_date'],
                $bf['end_date'],
                t('calendar.company_holiday', ['label' => $bf['label']])
            );
        }
    }
}
