<?php
/**
 * Status changes of employees' absence requests: submit, approve, reject,
 * withdraw. Each change only succeeds from the expected status (an UPDATE
 * with a status condition), so a double click or a parallel decision never
 * changes a request twice. The leave account follows from the status
 * (LeaveAllowanceService::usage); nothing is booked here.
 */
class LeaveRequestService {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /**
     * New open request. requested_by is the requester's employee ID (absences
     * entered by planning have none).
     *
     * @param array{employee_id: string, type_id: string, start_date: string, end_date: string, note: string,
     *   substitute_id: ?string, days: float, half_day_start: int, half_day_end: int,
     *   special_leave_reason_id: int|string|null} $request
     * @return int ID of the request
     */
    public function submit(array $request): int {
        $this->db->prepare("
            INSERT INTO absences
            (employee_id, type_id, start_date, end_date, note, substitute_id, days,
             half_day_start, half_day_end, special_leave_reason_id, status, requested_by, requested_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $request['employee_id'], $request['type_id'], $request['start_date'], $request['end_date'], $request['note'],
            $request['substitute_id'], $request['days'], $request['half_day_start'], $request['half_day_end'],
            $request['special_leave_reason_id'], AbsenceStatus::REQUESTED, $request['employee_id'],
            // UTC like decided_at (CURRENT_TIMESTAMP); the UI shows local time
            gmdate('Y-m-d H:i:s'),
        ]);
        return (int)$this->db->lastInsertId();
    }

    /** requested -> approved; false if the request is not (or no longer) open */
    public function approve(int $id, string $decidedBy): bool {
        $stmt = $this->db->prepare("
            UPDATE absences SET status = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP
            WHERE id = ? AND status = ?
        ");
        $stmt->execute([AbsenceStatus::APPROVED, $decidedBy, $id, AbsenceStatus::REQUESTED]);
        return $stmt->rowCount() === 1;
    }

    /** requested -> rejected; false if the request is not (or no longer) open */
    public function reject(int $id, string $decidedBy, ?string $reason): bool {
        $stmt = $this->db->prepare("
            UPDATE absences SET status = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP, rejection_reason = ?
            WHERE id = ? AND status = ?
        ");
        $stmt->execute([AbsenceStatus::REJECTED, $decidedBy, $reason, $id, AbsenceStatus::REQUESTED]);
        return $stmt->rowCount() === 1;
    }

    /** The employee withdraws an open request; false if it is not (or no longer) open */
    public function withdraw(int $id): bool {
        $stmt = $this->db->prepare("
            UPDATE absences SET status = ?, decided_at = CURRENT_TIMESTAMP
            WHERE id = ? AND status = ?
        ");
        $stmt->execute([AbsenceStatus::CANCELLED, $id, AbsenceStatus::REQUESTED]);
        return $stmt->rowCount() === 1;
    }
}
