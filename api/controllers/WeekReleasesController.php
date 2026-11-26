<?php
/**
 * Week releases per area: only once a week is released for an area do
 * employees see its shifts in the portal, the calendar feed and on the
 * display. Admin and planner release all or single areas, the area manager
 * their own. Rules: WeekReleaseService.
 */
class WeekReleasesController extends BaseController {

    private function releases(): WeekReleaseService {
        return new WeekReleaseService($this->db);
    }

    /**
     * Year and week from the path or the input; 400 if they are missing (no
     * default of the current week) or the week does not exist
     *
     * @return array{0: int, 1: int}
     */
    private function requiredWeek(array $params): array {
        $year = $params['year'] ?? $this->body()->raw('year');
        $week = $params['week'] ?? $this->body()->raw('week');
        if ($year === null || $year === '' || $week === null || $week === '') {
            $this->fail(t('releases.week_required'), 400);
        }
        return $this->week($year, $week);
    }

    /**
     * Requested areas from the input ("area_ids": list of ids, without it all
     * allowed ones), limited to the allowed ones; otherwise 400 or 403
     *
     * @return list<string>
     */
    private function areasFromInput(array $user): array {
        $requested = $this->body()->has('area_ids') ? $this->body()->list('area_ids') : null;
        if ($requested !== null && array_filter($requested, fn($id) => !is_string($id) && !is_int($id))) {
            $this->fail(t('common.area_ids_invalid'), 400);
        }
        return $this->scope($user)->areasInScope($requested);
    }

    /** Release state per area and combined (for the planner) */
    private function releaseState(array $user, int $year, int $week): array {
        $status = $this->releases()->status($year, $week);
        $areas = [];
        foreach ($this->scope($user)->areasInScope() as $areaId) {
            $areas[$areaId] = $status[$areaId] ?? null;
        }
        $values = array_filter($areas);
        return [
            'released' => $values !== [],
            'all_released' => $areas !== [] && count($values) === count($areas),
            'status' => in_array('draft', $values, true) ? 'draft' : ($values ? 'released' : null),
            'has_changes' => in_array('draft', $values, true),
            'areas' => $areas,
        ];
    }

    /**
     * GET /week-releases?year=
     * Released weeks (one row per week and area)
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        $sql = "SELECT * FROM week_releases";
        $sqlParams = [];
        $year = $this->query()->int('year');
        if ($year !== null) {
            $sql .= " WHERE year = ?";
            $sqlParams[] = $year;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY year DESC, week DESC");
        $stmt->execute($sqlParams);
        $areas = $this->scope($user)->areasInScope();
        return $this->ok(array_values(array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            fn(array $row) => in_array($row['area_id'], $areas, true)
        )));
    }

    /**
     * POST /week-releases {year, week, area_ids?, send_email?}
     * Releases the week for the areas (without area_ids: all allowed ones)
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek([]);
        $areas = $this->areasFromInput($user);

        // Without an explicit value the setting 'mail_on_release_default'
        // applies; read before releasing so an invalid value releases nothing
        $sendEmail = $this->body()->has('send_email')
            ? $this->body()->bool('send_email')
            : Settings::enabled($this->db, 'portal', 'mail_on_release_default');

        $newAreas = $this->releases()->release($year, $week, $areas, $user['username']);
        $mails = ($sendEmail && $newAreas) ? $this->sendReleaseEmail($year, $week, $newAreas) : null;
        AuditService::logWeek($this->db, $user, 'week_release', 'week_release', $year, $week, [
            'area_ids' => $areas, 'emails_sent' => $mails['sent'] ?? 0, 'emails_failed' => $mails['failed'] ?? 0,
        ]);

        return $this->ok(['year' => $year, 'week' => $week, 'area_ids' => $areas, 'emails' => $mails]);
    }

    /**
     * DELETE /week-releases/{year}/{week}?area_ids=a,b
     * Draft mode: the week stays visible, changes are collected and reported
     * on the next release
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek($params);
        // Comma-separated (?area_ids=a,b) or as a list (?area_ids[]=a); list_from_query checks both
        $requested = list_from_query($this->query()->raw('area_ids'));
        $areas = $this->scope($user)->areasInScope($requested);
        $this->releases()->markDraft($year, $week, $areas);
        if ($areas) {
            AuditService::logWeek($this->db, $user, 'week_release_edit', 'week_release', $year, $week, ['area_ids' => $areas]);
        }
        return $this->ok();
    }

    /**
     * GET /week-releases/check/{year}/{week}
     * Release state of the week per area
     */
    public function check($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek($params);
        return $this->ok($this->releaseState($user, $year, $week));
    }

    /**
     * GET /week-releases/warnings/{year}/{week}
     * Warnings before a release (understaffed shifts, missing lead)
     */
    public function warnings($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek($params);
        $areas = $this->scope($user)->areasInScope();

        // All shifts of the week in the user's areas, also unstaffed ones
        $stmt = $this->db->prepare("
            SELECT ws.id, ws.area_id, ws.name AS shift_name, ws.weekday,
                   ws.required_staff, ws.needs_lead, b.name AS area_name
            FROM shifts ws
            JOIN areas b ON ws.area_id = b.id
            WHERE ws.year = ? AND ws.week = ?
            ORDER BY ws.start_time
        ");
        $stmt->execute([$year, $week]);
        $shifts = array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            fn(array $shift) => in_array((string)$shift['area_id'], $areas, true)
        );

        // Team staffing and lead per shift and day
        $stmt = $this->db->prepare("
            SELECT shift_id, date, SUM(as_lead = 0) AS team, MAX(as_lead) AS has_lead
            FROM assignments WHERE year = ? AND week = ?
            GROUP BY shift_id, date
        ");
        $stmt->execute([$year, $week]);
        $staffing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $staffing[$row['shift_id'] . '|' . $row['date']] = $row;
        }

        $understaffed = [];
        $noLead = [];
        foreach ($shifts as $shift) {
            $weekday = (int)$shift['weekday'];
            $date = (new DateTimeImmutable())->setISODate((int)$year, (int)$week, $weekday)->format('Y-m-d');
            $day = mb_substr(weekday_name($weekday), 0, 2) . ' ' . date('d.m.', strtotime($date));
            $current = $staffing[$shift['id'] . '|' . $date] ?? ['team' => 0, 'has_lead' => 0];
            $base = ['date' => $date, 'shift_name' => $shift['shift_name'], 'area_name' => $shift['area_name']];

            $required = (int)$shift['required_staff'];
            if ($required > 0 && (int)$current['team'] < $required) {
                $understaffed[] = $base + [
                    'type' => 'understaffed',
                    'assigned' => (int)$current['team'],
                    'required_staff' => $required,
                    'message' => t('releases.warning_understaffed', [
                        'day' => $day, 'shift' => $shift['shift_name'], 'assigned' => (int)$current['team'], 'required' => $required,
                    ])
                ];
            }
            if ((int)$shift['needs_lead'] === 1 && !(int)$current['has_lead']) {
                $noLead[] = $base + [
                    'type' => 'no_lead',
                    'message' => t('releases.warning_no_lead', ['day' => $day, 'shift' => $shift['shift_name']])
                ];
            }
        }
        $byDate = fn($a, $b) => strcmp($a['date'], $b['date']);
        usort($understaffed, $byDate);
        usort($noLead, $byDate);
        $warnings = array_merge($understaffed, $noLead);

        return $this->ok([
            'warnings' => $warnings,
            'count' => count($warnings),
            'has_warnings' => count($warnings) > 0
        ]);
    }

    /**
     * GET /week-releases/changes/{year}/{week}
     * Changes since the last release in the own areas
     */
    public function changes($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek($params);

        $state = $this->releaseState($user, $year, $week);
        if (!$state['released']) {
            return $this->ok(['changes' => [], 'status' => 'not_released', 'has_changes' => false]);
        }

        $changes = $this->releases()->pendingChanges($year, $week, $this->scope($user)->areasInScope());
        $affected = [];
        foreach ($changes as $change) {
            if ($change['employee_id'] && !isset($affected[$change['employee_id']])) {
                $affected[$change['employee_id']] = [
                    'id' => $change['employee_id'],
                    'name' => $change['employee_name'],
                    'email' => $change['employee_email']
                ];
            }
        }

        return $this->ok([
            'changes' => $changes,
            'affected_employees' => array_values($affected),
            'status' => $state['status'],
            'has_changes' => count($changes) > 0
        ]);
    }

    /**
     * POST /week-releases/re-release {year, week, area_ids?, notify_employees?, send_emails?}
     * Releases the areas again and notifies about the changes
     */
    public function reRelease($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        [$year, $week] = $this->requiredWeek([]);
        $areas = $this->areasFromInput($user);
        // Selection of the employees to notify (list of {id}); the addresses
        // always come from the master data
        $notifyEmployees = $this->body()->has('notify_employees') ? $this->body()->list('notify_employees') : null;
        if ($notifyEmployees !== null && array_filter($notifyEmployees, fn($e) => !is_array($e) || (isset($e['id']) && !is_scalar($e['id'])))) {
            $this->fail(t('releases.notify_employees_invalid'), 400);
        }
        $sendEmails = $this->body()->bool('send_emails', true);

        $releases = $this->releases();
        $changes = $releases->pendingChanges($year, $week, $areas);

        $changesByEmployee = [];
        foreach ($changes as $change) {
            if ($change['employee_id']) {
                $changesByEmployee[$change['employee_id']] ??= [
                    'name' => $change['employee_name'],
                    'email' => $change['employee_email'],
                    'changes' => []
                ];
                $changesByEmployee[$change['employee_id']]['changes'][] = $change;
            }
        }

        // Only release those areas again that were released already
        $released = array_keys($releases->status($year, $week));
        $releases->release($year, $week, array_values(array_intersect($areas, $released)), $user['username']);

        $employeesToNotify = [];
        if ($notifyEmployees !== null) {
            foreach ($notifyEmployees as $emp) {
                $empId = $emp['id'] ?? null;
                if ($empId && isset($changesByEmployee[$empId])) {
                    $employeesToNotify[$empId] = $changesByEmployee[$empId];
                }
            }
        } elseif ($sendEmails) {
            $employeesToNotify = $changesByEmployee;
        }

        // Employees whose mail fails stay pending and are notified again next time
        $emailsSent = 0;
        $emailsFailed = 0;
        $failedEmployeeIds = [];
        if ($employeesToNotify) {
            try {
                $emailService = new EmailService($this->db);
                foreach ($employeesToNotify as $employeeId => $employeeData) {
                    if ($employeeData['email']) {
                        $result = $emailService->sendChangeNotification(
                            $employeeData['email'], $employeeData['name'], $year, $week, $employeeData['changes']
                        );
                        if ($result['success']) {
                            $emailsSent++;
                        } else {
                            $emailsFailed++;
                            $failedEmployeeIds[] = (string)$employeeId;
                        }
                    }
                }
            } catch (Exception $e) {
                // e.g. mail sending not set up: all stay pending
                error_log("reRelease: email service error: " . $e->getMessage());
                $failedEmployeeIds = array_map('strval', array_keys($employeesToNotify));
                $emailsSent = 0;
                $emailsFailed = count($failedEmployeeIds);
            }
        }
        $releases->markChangesNotified($year, $week, $areas, $failedEmployeeIds);
        AuditService::logWeek($this->db, $user, 'week_re_release', 'week_release', $year, $week, [
            'area_ids' => $areas, 'changes' => count($changes), 'emails_sent' => $emailsSent, 'emails_failed' => $emailsFailed,
        ]);

        return $this->ok([
            'emails_sent' => $emailsSent,
            'emails_failed' => $emailsFailed,
            'changes_count' => count($changes)
        ]);
    }

    /**
     * Mails the employees planned in the areas about the release.
     *
     * @param list<string> $areas
     * @return array{configured: bool, sent: int, failed: int}
     */
    private function sendReleaseEmail(int $year, int $week, array $areas): array {
        $result = ['configured' => true, 'sent' => 0, 'failed' => 0];
        try {
            if (!EmailService::isEmailEnabled($this->db)) {
                $result['configured'] = false;
                return $result;
            }

            // Employees planned in these areas (team and lead) with an email address
            $placeholders = implode(',', array_fill(0, count($areas), '?'));
            $stmt = $this->db->prepare("
                SELECT DISTINCT m.id, m.name, m.email
                FROM employees m
                WHERE m.active = 1
                  AND m.email IS NOT NULL AND m.email != ''
                  AND m.id IN (
                      SELECT e.employee_id FROM assignments e JOIN shifts ws ON ws.id = e.shift_id
                      WHERE e.year = ? AND e.week = ? AND ws.area_id IN ($placeholders)
                  )
            ");
            $stmt->execute(array_merge([$year, $week], $areas));
            $recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($recipients)) {
                return $result;
            }

            // Period of the week for the mail text
            $dto = new DateTime();
            $dto->setISODate((int)$year, (int)$week);
            $from = $dto->format('d.m.Y');
            $dto->modify('+6 days');
            $to = $dto->format('d.m.Y');

            $emailService = new EmailService($this->db);
            $subject = t('releases.mail_subject', ['week' => $week, 'year' => $year]);

            foreach ($recipients as $recipient) {
                $body = t('releases.mail_body', ['name' => $recipient['name'], 'week' => $week, 'year' => $year, 'from' => $from, 'to' => $to]);

                $sent = $emailService->sendEmail($recipient['email'], $recipient['name'], $subject, $body);
                if (empty($sent['success'])) {
                    $result['failed']++;
                    error_log("Release mail to {$recipient['email']} failed: " . ($sent['error'] ?? 'unknown'));
                } else {
                    $result['sent']++;
                }
            }
        } catch (Exception $e) {
            // Mail errors must not block the release, but are reported
            error_log("sendReleaseEmail error: " . $e->getMessage());
            $result['failed'] = max(1, $result['failed']);
        }
        return $result;
    }
}
