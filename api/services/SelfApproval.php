<?php
/**
 * Decisions about one's own leave: whether a user who is an employee may
 * decide their own requests and cancellations, change their own leave
 * account or enter, change and delete their own absences directly
 * (setting leave.self_approval):
 *
 * - 'admins' (default): only admins; everyone else needs a second person
 * - 'nobody': nobody, admins included
 * - 'all': everyone with the role for the action
 *
 * The role and area checks of the action still apply; this is an extra rule.
 *
 * Direct entries of one's own absences are covered whatever the type: an
 * exception for types that are neither requestable nor count against an
 * allowance (e.g. sick) could be bypassed by planners, who may change those
 * flags (switch a type off, enter, switch it back). A second person enters
 * them, as for every other employee.
 */
class SelfApproval {
    /** Whether the user's own employee record is the given one */
    public static function isOwn(array $user, mixed $employeeId): bool {
        return !empty($user['employee_id']) && (string)$user['employee_id'] === (string)$employeeId;
    }

    /** Whether the user may decide about their own leave */
    public static function allowed(PDO $db, array $user): bool {
        return match (Settings::get($db, 'leave', 'self_approval')) {
            'all' => true,
            'admins' => ($user['role'] ?? null) === 'admin',
            default => false,
        };
    }

    /** Whether the user may decide about the leave of this employee */
    public static function mayDecide(PDO $db, array $user, mixed $employeeId): bool {
        return !self::isOwn($user, $employeeId) || self::allowed($db, $user);
    }

    /** 403 self_approval if the employee is the user and the setting does not allow it */
    public static function check(PDO $db, array $user, mixed $employeeId): void {
        if (!self::mayDecide($db, $user, $employeeId)) {
            throw new ApiError(ApiResponse::error(t('leave.self_approval_forbidden'), 403, 'self_approval'));
        }
    }
}
