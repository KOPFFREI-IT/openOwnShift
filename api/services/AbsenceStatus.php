<?php
/**
 * AbsenceStatus - statuses of absences and which of them take effect
 *
 * The absences table keeps rejected and cancelled rows (LeaveRequestService
 * only changes the status), so readers must filter:
 *
 * - EFFECTIVE:   the employee is absent -> blocks planning, reduces the
 *                target hours, shows on the display, ICS and reports.
 *                'cancel_requested' counts, because the cancellation is not
 *                approved yet and the absence still applies.
 * - OPEN:        request submitted, not decided yet. Shown as a hint or
 *                warning depending on context, but not as a hard absence.
 * - INEFFECTIVE: 'rejected', 'cancelled' -> must not take effect anywhere.
 */
class AbsenceStatus {
    public const REQUESTED = 'requested';
    public const APPROVED = 'approved';
    public const CANCEL_REQUESTED = 'cancel_requested';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';

    /** Counts as absent (planning, display, reports, target reduction) */
    public const EFFECTIVE = [self::APPROVED, self::CANCEL_REQUESTED];

    /** Open requests, not decided yet */
    public const OPEN = [self::REQUESTED];

    /** Effective + open (e.g. overlap checks and views with a status badge) */
    public const EFFECTIVE_OR_OPEN = [self::APPROVED, self::CANCEL_REQUESTED, self::REQUESTED];

    /** SQL fragment "column IN (...)" for effective statuses */
    public static function sqlEffective(string $column = 'a.status'): string {
        return "{$column} IN ('approved', 'cancel_requested')";
    }

    /** SQL fragment for effective + open statuses */
    public static function sqlEffectiveOrOpen(string $column = 'a.status'): string {
        return "{$column} IN ('approved', 'cancel_requested', 'requested')";
    }
}
