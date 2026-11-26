<?php
/**
 * Mail notifications about leave and absence requests. Whether a mail goes
 * out is controlled by the leave settings mail_on_*. Schedule planning learns
 * when new absences hit planned shifts (to the mail setting notify_schedule,
 * empty = off).
 *
 * Notifications run after the actual action. If sending fails, that is
 * logged; the action itself stays valid.
 */
class NotificationService {
    private PDO $db;
    private ?EmailService $emailService = null;

    public function __construct(PDO $db, ?EmailService $emailService = null) {
        $this->db = $db;
        $this->emailService = $emailService;
    }

    /** Planners and leave managers: a new request is waiting. */
    public function notifyRequestSubmitted($requestId): void {
        $request = $this->loadRequest($requestId);
        if (!$request || !$this->enabled('mail_on_request')) {
            return;
        }
        $this->toManagers(
            t('notifications.request_new_subject', ['type' => $request['type_name']]),
            t('notifications.request_new_body', ['type' => $request['type_name']]) . $this->details($request, true)
        );
    }

    /** Employee: request approved or rejected. */
    public function notifyRequestDecided($requestId, bool $approved, ?string $reason = null): void {
        $request = $this->loadRequest($requestId);
        if (!$request || !$this->enabled($approved ? 'mail_on_approval' : 'mail_on_rejection')) {
            return;
        }
        $params = ['name' => $request['employee_name'], 'type' => $request['type_name']];
        $text = $approved
            ? t('notifications.request_approved_body', $params)
            : t('notifications.request_rejected_body', $params);
        if (!$approved && $reason) {
            $text .= t('notifications.reason', ['reason' => $reason]);
        }
        $subject = $approved
            ? t('notifications.request_approved_subject', ['type' => $request['type_name']])
            : t('notifications.request_rejected_subject', ['type' => $request['type_name']]);
        $this->toEmployee($request, $subject, $text . $this->details($request, false));
    }

    /** Planners and leave managers: an employee wants to cancel an approved absence. */
    public function notifyCancellationRequested($requestId): void {
        $request = $this->loadRequest($requestId);
        if (!$request || !$this->enabled('mail_on_cancellation')) {
            return;
        }
        $text = t('notifications.cancellation_requested_body', ['name' => $request['employee_name']])
            . $this->details($request, false);
        if ($request['cancellation_reason']) {
            $text .= t('notifications.reason', ['reason' => $request['cancellation_reason']]);
        }
        $this->toManagers(t('notifications.cancellation_requested_subject', ['type' => $request['type_name']]), $text);
    }

    public function notifyCancellationApproved($requestId): void {
        $request = $this->loadRequest($requestId);
        if (!$request || !$this->enabled('mail_on_cancellation')) {
            return;
        }
        $this->toEmployee($request, t('notifications.cancellation_approved_subject', ['type' => $request['type_name']]),
            t('notifications.cancellation_approved_body', ['name' => $request['employee_name']])
            . $this->details($request, false)
            . ($request['has_allowance'] ? t('notifications.cancellation_approved_credit') : ''));
    }

    public function notifyCancellationRejected($requestId, ?string $reason = null): void {
        $request = $this->loadRequest($requestId);
        if (!$request || !$this->enabled('mail_on_cancellation')) {
            return;
        }
        $text = t('notifications.cancellation_rejected_body', ['name' => $request['employee_name']])
            . $this->details($request, false);
        if ($reason) {
            $text .= t('notifications.reason', ['reason' => $reason]);
        }
        $this->toEmployee($request, t('notifications.cancellation_rejected_subject', ['type' => $request['type_name']]),
            $text . t('notifications.cancellation_rejected_footer'));
    }
    private function enabled(string $setting): bool {
        return Settings::enabled($this->db, 'leave', $setting);
    }

    private function loadRequest($requestId): ?array {
        $stmt = $this->db->prepare("
            SELECT a.*, m.name AS employee_name, m.email,
                   COALESCE(at.name, ?) AS type_name, COALESCE(at.has_allowance, 0) AS has_allowance
            FROM absences a
            JOIN employees m ON a.employee_id = m.id
            LEFT JOIN absence_types at ON a.type_id = at.id
            WHERE a.id = ?
        ");
        $stmt->execute([t('notifications.type_fallback'), $requestId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function details(array $request, bool $withName): string {
        $text = t('notifications.details');
        if ($withName) {
            $text .= t('notifications.details_employee', ['name' => $request['employee_name']]);
        }
        $text .= t('notifications.details_type', ['type' => $request['type_name']]);
        $text .= t('notifications.details_period', [
            'start' => self::formatDate($request['start_date']), 'end' => self::formatDate($request['end_date']),
        ]);
        if (!empty($request['days'])) {
            $days = (float)$request['days'];
            $number = floor($days) == $days ? (string)(int)$days : number_format($days, 1, ',', '');
            $text .= $days == 1
                ? t('notifications.details_days_one', ['count' => $number])
                : t('notifications.details_days', ['count' => $number]);
        }
        return $text . "\n";
    }

    /** To the address configured for leave notifications (notify_leave) */
    private function toManagers(string $subject, string $text): void {
        $address = Settings::get($this->db, 'mail', 'notify_leave');
        if ($address) {
            $this->send($address, t('notifications.leave_recipient'), $subject,
                $text . t('notifications.leave_footer'));
        }
    }

    private function toEmployee(array $request, string $subject, string $text): void {
        if ($request['email']) {
            $this->send($request['email'], $request['employee_name'], $subject, $text);
        }
    }

    private function send(string $address, string $name, string $subject, string $text): void {
        try {
            $this->emailService ??= new EmailService($this->db);
            $result = $this->emailService->sendEmail($address, $name, $subject, $text);
            if (empty($result['success'])) {
                error_log("Notification to $address not sent: " . ($result['error'] ?? 'unknown'));
            }
        } catch (Exception $e) {
            error_log("Notification to $address failed: " . $e->getMessage());
        }
    }

    /**
     * Schedule planning: because of a new absence employees are missing in
     * shifts already planned. If the person who triggered it has the planning
     * address, no mail is sent (they see the warning in the interface).
     *
     * @param list<array{name: string, shifts: list<array<string, mixed>>}> $affected
     */
    public function notifyAffectedShifts(string $event, array $affected, ?string $triggeredByEmail): void {
        $address = trim(Settings::get($this->db, 'mail', 'notify_schedule'));
        if ($address === '' || !$affected || strcasecmp($address, trim((string)$triggeredByEmail)) === 0) {
            return;
        }
        $text = t('notifications.shifts_affected_body', ['event' => $event]);
        foreach ($affected as $entry) {
            $text .= $entry['name'] . ":\n";
            foreach ($entry['shifts'] as $s) {
                $time = !empty($s['start_time']) ? ", {$s['start_time']}-{$s['end_time']}" : '';
                $area = !empty($s['area_name']) ? " ({$s['area_name']})" : '';
                $text .= "- " . self::formatDate($s['date']) . ": {$s['shift_name']}{$area}{$time}\n";
            }
            $text .= "\n";
        }
        $this->send($address, t('notifications.schedule_recipient'), t('notifications.shifts_affected_subject'), $text);
    }

    private static function formatDate(?string $date): string {
        $ts = $date ? strtotime($date) : false;
        return $ts ? date('d.m.Y', $ts) : (string)$date;
    }
}
