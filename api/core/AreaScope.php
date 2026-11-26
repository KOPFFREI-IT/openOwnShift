<?php
/**
 * What a signed-in user may reach by area: an area manager only the areas
 * assigned to them (table user_areas), every other role all areas. Access
 * checks end the action with an ApiError (403/404/400), like
 * BaseController::fail(). Controllers get an instance via $this->scope($user).
 */
final class AreaScope {
    /** @var list<string>|null|false false = not read yet */
    private array|null|false $allowed = false;

    public function __construct(private readonly PDO $db, private readonly array $user) {}

    /**
     * Areas the user is restricted to: the assigned areas of an area manager,
     * null (no restriction) for all other roles. What a role may do at all is
     * checked by requireRole.
     *
     * @return list<string>|null
     */
    public function allowedAreas(): ?array {
        if ($this->allowed === false) {
            $this->allowed = null;
            if ($this->user['role'] === 'area_manager') {
                $stmt = $this->db->prepare("SELECT area_id FROM user_areas WHERE user_id = ?");
                $stmt->execute([$this->user['id']]);
                $this->allowed = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            }
        }
        return $this->allowed;
    }

    /**
     * Requested areas, restricted to the allowed ones (403 otherwise); without
     * a request all allowed areas.
     *
     * @param mixed $requested list of area ids or null
     * @return list<string>
     */
    public function areasInScope(mixed $requested = null): array {
        $allowed = $this->allowedAreas()
            ?? array_map('strval', $this->db->query("SELECT id FROM areas")->fetchAll(PDO::FETCH_COLUMN));
        if (!is_array($requested) || $requested === []) {
            return $allowed;
        }
        $requested = array_map('strval', $requested);
        if (array_diff($requested, $allowed)) {
            self::fail(t('common.area_forbidden'), 403);
        }
        return array_values($requested);
    }

    /** 403 if the user is not responsible for the area */
    public function requireArea(?string $areaId): void {
        $allowed = $this->allowedAreas();
        if ($allowed !== null && ($areaId === null || !in_array($areaId, $allowed, true))) {
            self::fail(t('common.area_forbidden'), 403);
        }
    }

    /**
     * SQL condition " AND <column> IN (...)" for the user's areas, empty for
     * roles without restriction.
     */
    public function areaSql(string $column, array &$params): string {
        $allowed = $this->allowedAreas();
        if ($allowed === null) {
            return '';
        }
        if ($allowed === []) {
            return ' AND 0';
        }
        array_push($params, ...$allowed);
        return " AND {$column} IN (" . implode(',', array_fill(0, count($allowed), '?')) . ")";
    }

    /**
     * SQL condition for employees who belong to one of the user's areas
     * ($employeeColumn holds the employee id), empty for roles without restriction.
     */
    public function employeeSql(string $employeeColumn, array &$params): string {
        $allowed = $this->allowedAreas();
        if ($allowed === null) {
            return '';
        }
        if ($allowed === []) {
            return ' AND 0';
        }
        array_push($params, ...$allowed);
        return ' AND ' . EmployeeAreas::inAreasSql($employeeColumn, count($allowed));
    }

    /** 403 if the week's shift is not in one of the user's areas (404 if it does not exist) */
    public function requireShift(mixed $shiftId): void {
        if ($this->allowedAreas() === null) {
            return;
        }
        $stmt = $this->db->prepare("SELECT area_id FROM shifts WHERE id = ?");
        $stmt->execute([$shiftId]);
        $areaId = $stmt->fetchColumn();
        if ($areaId === false) {
            self::fail(t('common.shift_not_found'), 404);
        }
        $this->requireArea((string)$areaId);
    }

    /** 404 if the employee does not exist; 403 if they belong to none of the user's areas */
    public function requireEmployee(mixed $employeeId): void {
        $stmt = $this->db->prepare("SELECT 1 FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        if (!$stmt->fetchColumn()) {
            self::fail(t('common.employee_not_found'), 404);
        }
        if ($this->allowedAreas() === null) {
            return;
        }
        $params = [$employeeId];
        $stmt = $this->db->prepare("SELECT 1 FROM employees m WHERE m.id = ?" . $this->employeeSql('m.id', $params));
        $stmt->execute($params);
        if (!$stmt->fetchColumn()) {
            self::fail(t('common.employee_forbidden'), 403);
        }
    }

    /** Employee id of the user's own account; accounts without an employee (e.g. admin) get 400 */
    public function ownEmployeeId(): string {
        if (empty($this->user['employee_id'])) {
            self::fail(t('common.no_employee'), 400);
        }
        return (string)$this->user['employee_id'];
    }

    /** 400 if the area does not exist */
    public static function requireAreaExists(PDO $db, mixed $areaId): void {
        $stmt = $db->prepare("SELECT 1 FROM areas WHERE id = ?");
        $stmt->execute([(string)$areaId]);
        if (!$stmt->fetchColumn()) {
            self::fail(t('common.area_unknown'), 400);
        }
    }

    /**
     * Area ids from the input (e.g. the areas of an area manager): a list of
     * existing areas, otherwise 400. Missing means an empty list.
     *
     * @return list<string>
     */
    public static function areaIdsFromInput(PDO $db, mixed $value): array {
        if ($value === null || $value === '') {
            return [];
        }
        if (!is_array($value) || array_filter($value, fn($id) => !is_string($id) && !is_int($id))) {
            self::fail(t('common.area_ids_invalid'), 400);
        }
        $ids = array_values(array_unique(array_map('strval', $value)));
        if ($ids) {
            $stmt = $db->prepare("SELECT COUNT(*) FROM areas WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $stmt->execute($ids);
            if ((int)$stmt->fetchColumn() !== count($ids)) {
                self::fail(t('common.area_missing'), 400);
            }
        }
        return $ids;
    }

    /** @return never */
    private static function fail(string $message, int $status) {
        throw new ApiError(ApiResponse::error($message, $status));
    }
}
