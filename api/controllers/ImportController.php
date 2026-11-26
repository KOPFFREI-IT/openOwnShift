<?php
/**
 * Copies shifts from another week or another day into the target week,
 * optionally with team and lead assignments.
 */
class ImportController extends BaseController {
    /** Area condition of an area manager (" AND area_id IN (...)") and its parameters */
    private string $ownAreasSql = '';
    private array $ownAreasParams = [];
    /** Employee condition of an area manager (only assignments of their employees) and its parameters */
    private string $ownEmployeesSql = '';
    private array $ownEmployeesParams = [];

    /**
     * POST /import/shifts
     *
     * Body: {
     *   "source_type": "week" | "day" | "last_week",
     *   "source_week": 46, "source_year": 2025,   // with "week"
     *   "source_date": "2025-11-23",              // with "day"
     *   "target_date": "2025-11-30",              // with "day", optional; otherwise the same weekday of the target week
     *   "target_week": 47, "target_year": 2025,
     *   "options": {
     *     "structure_only": true,     // no assignments, takes precedence over with_employees
     *     "with_employees": false,    // copy team and lead assignments as well
     *     "delete_existing": false    // empty the target first
     *   }
     * }
     */
    public function importShifts(): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        // An area manager only copies and deletes shifts of their areas
        $this->ownAreasSql = $this->scope($user)->areaSql('area_id', $this->ownAreasParams);
        $this->ownEmployeesSql = $this->scope($user)->employeeSql('employees.id', $this->ownEmployeesParams);

        $input = $this->body();
        $sourceType = $input->string('source_type');
        if (empty($input->raw('target_week')) || empty($input->raw('target_year'))) {
            $this->fail(t('import.target_required'));
        }
        [$targetYear, $targetWeek] = $this->week($input->raw('target_year'), $input->raw('target_week'));

        $options = new Input($input->object('options'));
        $withEmployees = !$options->bool('structure_only') && $options->bool('with_employees');
        $deleteExisting = $options->bool('delete_existing');

        switch ($sourceType) {
            case 'last_week':
            case 'week':
                if ($sourceType === 'last_week') {
                    $previousWeek = (new DateTime())->setISODate($targetYear, $targetWeek)->modify('-7 days');
                    $sourceYear = (int)$previousWeek->format('o');
                    $sourceWeek = (int)$previousWeek->format('W');
                } elseif (empty($input->raw('source_week')) || empty($input->raw('source_year'))) {
                    $this->fail(t('import.source_week_required'));
                } else {
                    [$sourceYear, $sourceWeek] = $this->week($input->raw('source_year'), $input->raw('source_week'));
                }
                $sourceShifts = $this->loadShifts('year = ? AND week = ?', [$sourceYear, $sourceWeek]);
                $target = ['year' => $targetYear, 'week' => $targetWeek, 'weekday' => null];
                $offsetDays = $this->daysBetween(
                    (new DateTime())->setISODate($sourceYear, $sourceWeek),
                    (new DateTime())->setISODate($targetYear, $targetWeek)
                );
                break;

            case 'day':
                // Own messages instead of Input::date(): tell a missing date from an invalid one
                $sourceText = $input->string('source_date');
                if (!is_date($sourceText)) {
                    $this->fail(t('import.source_date_required'));
                }
                $targetText = $input->string('target_date');
                if (!empty($targetText) && !is_date($targetText)) {
                    $this->fail(t('import.target_date_invalid'));
                }
                $sourceDate = new DateTime($sourceText);
                $targetDate = !empty($targetText)
                    ? new DateTime($targetText)
                    : (new DateTime())->setISODate($targetYear, $targetWeek, (int)$sourceDate->format('N'));
                $sourceShifts = $this->loadShifts('year = ? AND week = ? AND weekday = ?', [
                    (int)$sourceDate->format('o'),
                    (int)$sourceDate->format('W'),
                    (int)$sourceDate->format('N'),
                ]);
                $target = [
                    'year' => (int)$targetDate->format('o'),
                    'week' => (int)$targetDate->format('W'),
                    'weekday' => (int)$targetDate->format('N'),
                ];
                $offsetDays = $this->daysBetween($sourceDate, $targetDate);
                break;

            default:
                $this->fail(t('import.source_type_invalid'));
        }

        if (empty($sourceShifts)) {
            $this->fail(t('import.source_empty'), 404);
        }

        try {
            $result = $this->transaction(fn() => $this->copy(
                $sourceShifts, $target, $offsetDays, $withEmployees, $deleteExisting
            ));
        } catch (Exception $e) {
            $this->safeError(t('import.failed'), $e);
        }

        return $this->ok($result);
    }

    private function loadShifts(string $where, array $params): array {
        $stmt = $this->db->prepare("
            SELECT id, weekday, name, start_time, end_time, hours,
                   required_staff, area_id, needs_lead, color, group_id, group_name, qualification_id
            FROM shifts
            WHERE $where{$this->ownAreasSql}
            ORDER BY weekday, start_time
        ");
        $stmt->execute(array_merge($params, $this->ownAreasParams));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Breaks and assignments of the source are read before the target is
     * emptied: source and target can be the same shifts.
     *
     * @param array{year: int, week: int, weekday: ?int} $target weekday null = weekday of the source
     */
    private function copy(array $sourceShifts, array $target, int $offsetDays, bool $withEmployees, bool $deleteExisting): array {
        $service = new ShiftService($this->db, $this->currentUser());
        $sourceIds = array_map(fn($s) => (string)$s['id'], $sourceShifts);
        $breaks = array_combine($sourceIds, array_map(fn($id) => $service->breaks($id), $sourceIds));
        $assignments = $withEmployees ? $this->loadAssignments($sourceIds) : [];

        $deleted = 0;
        if ($deleteExisting) {
            $deleted = $target['weekday'] === null
                ? $service->delete('year = ? AND week = ?' . $this->ownAreasSql, array_merge([$target['year'], $target['week']], $this->ownAreasParams))
                : $service->delete('year = ? AND week = ? AND weekday = ?' . $this->ownAreasSql, array_merge([$target['year'], $target['week'], $target['weekday']], $this->ownAreasParams));
        }

        $groups = [];
        $mapping = [];
        foreach ($sourceShifts as $shift) {
            $newId = $service->copy($shift, $target['year'], $target['week'], $target['weekday'] ?? (int)$shift['weekday'], $groups);
            $service->addBreaks($newId, $breaks[(string)$shift['id']]);
            $mapping[(string)$shift['id']] = $newId;
        }

        $result = [
            'created_count' => count($mapping),
            'deleted_count' => $deleted,
            'assignments_copied' => 0,
            'assignments_skipped' => 0,
            'skipped_assignments' => [],
            'target_week' => $target['week'],
            'target_year' => $target['year'],
        ];
        if ($withEmployees) {
            [$result['assignments_copied'], $result['skipped_assignments']] = $this->copyAssignments($assignments, $mapping, $offsetDays);
            $result['assignments_skipped'] = count($result['skipped_assignments']);
        }
        if ($target['weekday'] !== null) {
            $result['target_weekday'] = $target['weekday'];
        }
        if ($deleted > 0) {
            AuditService::logWeek($this->db, $this->currentUser(), 'week_shifts_delete', 'shift', $target['year'], $target['week'],
                ['shifts' => $deleted, 'weekday' => $target['weekday'], 'source' => 'import']);
        }
        return $result;
    }

    /**
     * Team and lead assignments of the shifts
     *
     * @param list<string> $shiftIds
     * @return list<array{as_lead: int, person: string, shift_id: string, date: string}>
     */
    private function loadAssignments(array $shiftIds): array {
        if (!$shiftIds) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($shiftIds), '?'));
        $stmt = $this->db->prepare("
            SELECT as_lead, employee_id AS person, shift_id, date FROM assignments WHERE shift_id IN ($placeholders)
            ORDER BY as_lead, id
        ");
        $stmt->execute($shiftIds);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Copies team and lead assignments to the new shifts, moved by
     * $offsetDays. Not taken over is whoever may not be planned on the new day
     * (hard rules of AssignmentCheck: absent, inactive, qualification, work
     * days, rules, time conflict) and, for an area manager, whoever belongs
     * to none of their areas. In released weeks the assignments are recorded
     * as changes.
     *
     * @param list<array{as_lead: int, person: string, shift_id: string, date: string}> $assignments
     * @param array<string, string> $mapping old shift id => new shift id
     * @return array{0: int, 1: list<array{name: string, date: string, reasons: list<string>}>}
     *   copied assignments and the skipped ones with reasons
     */
    private function copyAssignments(array $assignments, array $mapping, int $offsetDays): array {
        $releases = new WeekReleaseService($this->db, $this->currentUser());
        $check = new AssignmentCheck($this->db);
        $areaStmt = $this->db->prepare("SELECT area_id FROM shifts WHERE id = ?");
        $nameStmt = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
        $inOwnAreas = $this->db->prepare("SELECT 1 FROM employees WHERE id = ?{$this->ownEmployeesSql}");

        $copied = 0;
        $skipped = [];
        foreach ($assignments as $assignment) {
            $asLead = (int)$assignment['as_lead'];
            $type = $asLead ? 'lead_add' : 'assignment_add';
            $date = (new DateTime($assignment['date']))->modify(sprintf('%+d days', $offsetDays));
            $day = $date->format('Y-m-d');
            $newShift = $mapping[(string)$assignment['shift_id']];

            $reasons = [];
            if ($this->ownEmployeesSql !== '') {
                $inOwnAreas->execute(array_merge([$assignment['person']], $this->ownEmployeesParams));
                if ($inOwnAreas->fetchColumn() === false) {
                    $reasons[] = t('import.not_in_your_areas');
                }
                $inOwnAreas->closeCursor();
            }
            $reasons = $reasons ?: $check->check((string)$assignment['person'], $newShift, $day, (bool)$asLead)['hard'];
            if ($reasons) {
                $nameStmt->execute([$assignment['person']]);
                $name = $nameStmt->fetchColumn();
                $nameStmt->closeCursor();
                $skipped[] = ['name' => $name === false ? (string)$assignment['person'] : (string)$name, 'date' => $day, 'reasons' => $reasons];
                continue;
            }

            $year = (int)$date->format('o');
            $week = (int)$date->format('W');
            $this->db->prepare("INSERT OR IGNORE INTO assignments (year, week, employee_id, shift_id, date, as_lead) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$year, $week, $assignment['person'], $newShift, $day, $asLead]);
            $areaStmt->execute([$newShift]);
            $area = $areaStmt->fetchColumn();
            $areaStmt->closeCursor();
            $releases->recordChange($year, $week, $area === false ? null : (string)$area, $type,
                $releases->changedBy(), $assignment['person'], $day, $newShift);
            $copied++;
        }
        return [$copied, $skipped];
    }

    private function daysBetween(DateTime $from, DateTime $to): int {
        return (int)$from->setTime(0, 0)->diff($to->setTime(0, 0))->format('%r%a');
    }
}
