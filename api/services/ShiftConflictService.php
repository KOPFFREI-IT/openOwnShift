<?php
/**
 * Planned shifts that an absence or changed work days hit: as a warning in
 * the response (field "warning", grouped by calendar week) and, for future
 * shifts, as a mail to the schedule planning (SMTP setting notify_schedule).
 */
final class ShiftConflictService {
    public function __construct(private readonly PDO $db, private readonly NotificationService $notifier) {}

    /**
     * Warning about planned shifts, null without shifts
     *
     * @param list<array{date: string, week: int|string, year: int|string, shift_name: string}> $shifts
     */
    public static function warning(array $shifts, string $message, array $extra = []): ?array {
        if (!$shifts) {
            return null;
        }
        $byWeek = [];
        foreach ($shifts as $shift) {
            $byWeek["KW {$shift['week']}/{$shift['year']}"][] = [
                'date' => $shift['date'],
                'shift_name' => $shift['shift_name'],
            ];
        }
        return [
            'kind' => 'shift_conflict',
            'message' => $message,
            'affected_weeks' => array_keys($byWeek),
            'details' => $byWeek,
            'shift_count' => count($shifts),
        ] + $extra;
    }

    /**
     * An absence has taken effect: planned shifts in the period come back as a
     * warning, future ones also go to the schedule planning by mail.
     *
     * @param string $reason e.g. "Abwesenheit genehmigt"
     * @param bool $report false = warning only (period unchanged, already reported)
     */
    public function checkAbsence(
        array $user, string $employeeId, string $from, string $to, string $reason, string $message, bool $report = true
    ): ?array {
        $shifts = (new ValidationService($this->db))->plannedShifts($employeeId, $from, $to);
        if ($report) {
            $this->reportAffectedShifts($user, $reason, $from, $to, [$employeeId => $shifts]);
        }
        return self::warning($shifts, $message);
    }

    /**
     * Reports future planned shifts of employees who are missing because of a
     * new absence to the schedule planning.
     *
     * @param array<string, list<array<string, mixed>>> $byEmployee employee id => planned shifts
     */
    public function reportAffectedShifts(array $user, string $reason, string $from, string $to, array $byEmployee): void {
        $today = date('Y-m-d');
        $affected = [];
        foreach ($byEmployee as $employeeId => $shifts) {
            $future = array_values(array_filter($shifts, fn($s) => $s['date'] >= $today));
            if ($future) {
                $stmt = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
                $stmt->execute([(string)$employeeId]);
                $affected[] = ['name' => (string)($stmt->fetchColumn() ?: $employeeId), 'shifts' => $future];
            }
        }
        if ($affected) {
            $this->notifier->notifyAffectedShifts(
                t('common.notice_reason', [
                    'reason' => $reason,
                    'from' => date('d.m.Y', strtotime($from)),
                    'to' => date('d.m.Y', strtotime($to)),
                    'user' => $user['username'] ?? t('common.unknown_user'),
                ]),
                $affected,
                $user['email'] ?? null
            );
        }
    }
}
