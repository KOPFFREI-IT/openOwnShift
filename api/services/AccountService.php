<?php
/**
 * Rules for user accounts that several controllers share: at least one active
 * admin remains, and an employee and their account keep one common e-mail
 * address. Violations are thrown as InvalidArgumentException (400) or
 * RuleConflict (409) with a message from the language file.
 */
final class AccountService {
    public function __construct(private readonly PDO $db) {}

    /**
     * Throws if an active admin would disappear (account $userId or the account
     * of employee $employeeId is demoted, locked or deleted) and none would be
     * left afterwards.
     *
     * @throws RuleConflict
     */
    public function ensureAdminRemains(?string $userId = null, ?string $employeeId = null): void {
        $activeAdmins = "
            FROM users u LEFT JOIN employees m ON m.id = u.employee_id
            WHERE u.role = 'admin' AND u.active = 1 AND (u.employee_id IS NULL OR m.active = 1)
        ";
        $affected = $this->db->prepare("SELECT u.id $activeAdmins AND (u.id = ? OR u.employee_id = ?)");
        $affected->execute([$userId ?? '', $employeeId ?? '']);
        $ids = $affected->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $remaining = $this->db->prepare("SELECT COUNT(*) $activeAdmins AND u.id NOT IN ($placeholders)");
        $remaining->execute($ids);
        if ((int)$remaining->fetchColumn() === 0) {
            throw new RuleConflict(t('common.last_admin'));
        }
    }

    /**
     * Sets the e-mail address of an employee and their account together:
     * login, invitation and "forgot password" use the same address. Empty
     * removes it. $employeeId or (for accounts without an employee) $userId.
     *
     * @throws InvalidArgumentException invalid address
     * @throws RuleConflict another account already has the address
     */
    public function setEmail(?string $employeeId, ?string $userId, ?string $email): void {
        $email = trim((string)$email);
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254)) {
            throw new InvalidArgumentException(t('common.email_invalid'));
        }
        $email = $email !== '' ? $email : null;
        if ($email !== null) {
            // Other accounts, not the own one or that of the own employee. Their
            // user name counts as well: the login takes user name or e-mail.
            $stmt = $this->db->prepare("
                SELECT 1 FROM users WHERE (LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?))
                AND id != COALESCE(?, '') AND (? IS NULL OR COALESCE(employee_id, '') != ?)
            ");
            $stmt->execute([$email, $email, $userId, $employeeId, $employeeId]);
            $taken = (bool)$stmt->fetchColumn();
            $stmt->closeCursor();
            // For an account (or an employee with one) also the addresses of other
            // employees: "forgot password" and the login find accounts by the
            // employee's address as well. Employees without an account may share
            // an address in their master data.
            if (!$taken && $this->isAccount($employeeId, $userId)) {
                $stmt = $this->db->prepare("SELECT 1 FROM employees WHERE LOWER(email) = LOWER(?) AND id != COALESCE(?, '')");
                $stmt->execute([$email, $employeeId]);
                $taken = (bool)$stmt->fetchColumn();
                $stmt->closeCursor();
            }
            if ($taken) {
                throw new RuleConflict(t('common.email_taken'));
            }
        }
        if ($employeeId !== null) {
            $this->db->prepare("UPDATE employees SET email = ? WHERE id = ?")->execute([$email, $employeeId]);
            $this->db->prepare("UPDATE users SET email = ? WHERE employee_id = ?")->execute([$email, $employeeId]);
        } elseif ($userId !== null) {
            $this->db->prepare("UPDATE users SET email = ? WHERE id = ?")->execute([$email, $userId]);
        }
    }

    /** Whether the address belongs to an account: the account $userId or one of employee $employeeId */
    private function isAccount(?string $employeeId, ?string $userId): bool {
        if ($userId !== null) {
            return true;
        }
        $stmt = $this->db->prepare("SELECT 1 FROM users WHERE employee_id = ?");
        $stmt->execute([$employeeId ?? '']);
        $exists = (bool)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $exists;
    }
}
