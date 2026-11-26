<?php
/**
 * Qualifications: assignment to employees (with optional expiry date) and the
 * check whether an employee holds the qualification a shift requires on the
 * day of the assignment.
 */
class QualificationService {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /** @return list<array<string, mixed>> All qualifications with their employee count */
    public function all(): array {
        $rows = $this->db->query("
            SELECT q.*, (SELECT COUNT(*) FROM employee_qualifications mq WHERE mq.qualification_id = q.id) AS employee_count
            FROM qualifications q
            ORDER BY q.active DESC, q.name
        ")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn(array $q) => [
            'id' => (int)$q['id'],
            'name' => $q['name'],
            'description' => $q['description'],
            'required' => (bool)$q['required'],
            'active' => (bool)$q['active'],
            'employee_count' => (int)$q['employee_count'],
        ], $rows);
    }

    /**
     * @return array<string, list<array{id: int, valid_until: ?string}>> keyed by employee ID
     */
    public function byEmployee(): array {
        $result = [];
        foreach ($this->db->query("SELECT employee_id, qualification_id, valid_until FROM employee_qualifications") as $z) {
            $result[$z['employee_id']][] = ['id' => (int)$z['qualification_id'], 'valid_until' => $z['valid_until']];
        }
        return $result;
    }

    /**
     * Validates qualifications from request input
     *
     * @param mixed $entries list<array{id: int|string, valid_until?: ?string}>
     * @return array<int, ?string> qualification ID => expiry date (null = no expiry)
     * @throws InvalidArgumentException on an unknown qualification or invalid date
     */
    public function normalize($entries): array {
        if (!is_array($entries)) {
            throw new InvalidArgumentException(t('qualifications.list_invalid'));
        }
        $valid = array_flip(array_map('intval', $this->db->query("SELECT id FROM qualifications")->fetchAll(PDO::FETCH_COLUMN)));
        $result = [];
        foreach ($entries as $e) {
            $id = (int)($e['id'] ?? 0);
            $until = trim((string)($e['valid_until'] ?? ''));
            if (!isset($valid[$id])) {
                throw new InvalidArgumentException(t('qualifications.unknown'));
            }
            if ($until !== '' && !is_date($until)) {
                throw new InvalidArgumentException(t('qualifications.valid_until_invalid'));
            }
            $result[$id] = $until !== '' ? $until : null;
        }
        return $result;
    }

    /**
     * Replaces an employee's qualifications
     *
     * @param array<int, ?string> $qualifications from normalize()
     */
    public function setForEmployee(string $employeeId, array $qualifications): void {
        $this->db->prepare("DELETE FROM employee_qualifications WHERE employee_id = ?")->execute([$employeeId]);
        $insert = $this->db->prepare("INSERT INTO employee_qualifications (employee_id, qualification_id, valid_until) VALUES (?, ?, ?)");
        foreach ($qualifications as $id => $until) {
            $insert->execute([$employeeId, $id, $until]);
        }
    }

    /**
     * Validates the qualification a shift requires (empty = none)
     *
     * @throws InvalidArgumentException on an unknown qualification
     */
    public function shiftValue($value): ?int {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        $stmt = $this->db->prepare("SELECT id FROM qualifications WHERE id = ?");
        $stmt->execute([(int)$value]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new InvalidArgumentException(t('qualifications.unknown'));
        }
        return (int)$id;
    }

    /**
     * The qualification the shift requires if the employee lacks it on that day
     * (not assigned or expired), otherwise null. A deactivated qualification is
     * not required.
     *
     * @return array{id: int, name: string, required: bool}|null
     */
    public function missingFor(string $employeeId, $shiftId, string $date): ?array {
        $stmt = $this->db->prepare("
            SELECT q.id, q.name, q.required
            FROM shifts ws
            JOIN qualifications q ON q.id = ws.qualification_id AND q.active = 1
            WHERE ws.id = ?
            AND NOT EXISTS (
                SELECT 1 FROM employee_qualifications mq
                WHERE mq.qualification_id = q.id AND mq.employee_id = ?
                AND (mq.valid_until IS NULL OR mq.valid_until >= ?)
            )
        ");
        $stmt->execute([$shiftId, $employeeId, $date]);
        $q = $stmt->fetch(PDO::FETCH_ASSOC);
        return $q ? ['id' => (int)$q['id'], 'name' => $q['name'], 'required' => (bool)$q['required']] : null;
    }
}
