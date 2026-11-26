<?php
/**
 * EmailController: endpoints that send mail
 */
class EmailController extends BaseController {
    /** One connection to the mail server for all mails of the request */
    private ?EmailService $emailService = null;

    /**
     * POST /email/send-ics
     * Mails one employee the calendar of a week. Like the calendar feed, only
     * with shifts of released areas and only to active employees.
     */
    public function sendIcs($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $employeeId = $this->body()->string('employee_id');
        [$year, $week] = $this->week($this->body()->raw('year'), $this->body()->raw('week'));
        if ($employeeId === '') {
            $this->fail(t('mail.recipient_required'), 400);
        }

        $calendar = new CalendarService($this->db);
        $recipients = array_values(array_filter(
            $calendar->releasedWeekRecipients($year, $week),
            fn($m) => $m['id'] === $employeeId
        ));
        if (!$recipients) {
            $this->fail(t('mail.not_a_recipient'), 409);
        }
        return $this->ok($this->sendWeek($calendar, $recipients[0], $year, $week));
    }

    /**
     * POST /email/send-bulk
     * Mails the calendar of a week to everyone scheduled in released areas
     */
    public function sendBulk($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        [$year, $week] = $this->week($this->body()->raw('year'), $this->body()->raw('week'));

        $calendar = new CalendarService($this->db);
        $results = [];
        foreach ($calendar->releasedWeekRecipients($year, $week) as $employee) {
            $results[] = ['employee' => $employee['name'], 'email' => $employee['email']] + $this->sendWeek($calendar, $employee, $year, $week);
        }
        $sent = count(array_filter($results, fn($r) => $r['sent']));
        AuditService::logWeek($this->db, $user, 'mail_bulk_send', 'mail', $year, $week,
            ['kind' => 'calendar', 'recipients' => count($results), 'sent' => $sent]);
        return $this->ok([
            'results' => $results,
            'total' => count($results),
            'sent' => $sent,
        ]);
    }

    /** @return array{sent: bool, message: string} */
    private function sendWeek(CalendarService $calendar, array $employee, int $year, int $week): array {
        try {
            $ics = $calendar->week($employee['id'], $year, $week, [])->text();
            $this->emailService ??= new EmailService($this->db);
            $result = $this->emailService->sendICS($employee['email'], $employee['name'], $ics, $year, $week);
            return ['sent' => (bool)$result['success'], 'message' => (string)$result['message']];
        } catch (Exception $e) {
            error_log("ICS mail to {$employee['id']} failed: " . $e->getMessage());
            return ['sent' => false, 'message' => t('mail.send_failed')];
        }
    }

    /**
     * POST /email/test
     */
    public function sendTestEmail($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        try {
            $email = $this->body()->string('email');
            if ($email === '') {
                $this->fail(t('mail.address_required'), 400);
            }
            if (!EmailService::isEmailEnabled($this->db)) {
                $this->fail(t('mail.disabled_save_first'), 409);
            }

            $emailService = new EmailService($this->db);
            $result = $emailService->sendTestEmail($email);
            // sent: mail went out; detail: error text of the mail server for the admin
            return $this->ok(['sent' => (bool)$result['success'], 'message' => (string)$result['message']]
                + (isset($result['error']) ? ['detail' => (string)$result['error']] : []));
        } catch (RuntimeException $e) {
            // Setup error (e.g. key of the SMTP password): show it to the admin
            $this->fail($e->getMessage(), 500);
        } catch (Exception $e) {
            error_log("Test mail error: " . $e->getMessage());
            $this->fail(t('mail.send_failed'), 500);
        }
    }
}

