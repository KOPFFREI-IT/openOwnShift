<?php
/**
 * QualificationsController - maintains qualifications (master data)
 */
class QualificationsController extends BaseController {

    /**
     * GET /qualifikationen
     * All qualifications (including inactive ones) with their employee count
     */
    public function list($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::SCHEDULING_ROLES);
        return $this->ok((new QualificationService($this->db))->all());
    }

    /** Name, description and flags from the request */
    private function input(): array {
        $input = $this->body();
        $name = trim($input->string('name'));
        if ($name === '' || mb_strlen($name) > 60) {
            $this->fail(t('qualifications.name_invalid'), 400);
        }
        $description = trim($input->string('description'));
        return [
            'name' => $name,
            'description' => $description !== '' ? mb_substr($description, 0, 500) : null,
            'required' => $input->bool('required') ? 1 : 0,
            'active' => $input->bool('active', true) ? 1 : 0,
        ];
    }

    private function ensureNameAvailable(string $name, ?int $exceptId = null): void {
        $stmt = $this->db->prepare("SELECT id FROM qualifications WHERE name = ? COLLATE NOCASE AND id != ?");
        $stmt->execute([$name, $exceptId ?? 0]);
        if ($stmt->fetchColumn() !== false) {
            $this->fail(t('qualifications.name_taken'), 409, 'name_taken');
        }
    }

    /**
     * POST /qualifikationen
     */
    public function create($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $q = $this->input();
        $this->ensureNameAvailable($q['name']);
        $this->db->prepare("INSERT INTO qualifications (name, description, required, active) VALUES (?, ?, ?, ?)")
            ->execute([$q['name'], $q['description'], $q['required'], $q['active']]);
        $id = (int)$this->db->lastInsertId();
        $this->auditLog('qualification_create', 'qualification', (string)$id, $q['name'], null, $q);
        return $this->ok(['id' => $id]);
    }

    /**
     * PUT /qualifikationen/{id}
     */
    public function update($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $id = (int)($params['id'] ?? 0);
        $stmt = $this->db->prepare("SELECT * FROM qualifications WHERE id = ?");
        $stmt->execute([$id]);
        $old = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$old) {
            $this->fail(t('qualifications.not_found'), 404);
        }
        $q = $this->input();
        $this->ensureNameAvailable($q['name'], $id);
        $this->db->prepare("UPDATE qualifications SET name = ?, description = ?, required = ?, active = ? WHERE id = ?")
            ->execute([$q['name'], $q['description'], $q['required'], $q['active'], $id]);
        $this->auditLog('qualification_update', 'qualification', (string)$id, $q['name'], $old, $q);
        return $this->ok();
    }

    /**
     * DELETE /qualifikationen/{id}
     * Removes the qualification from all employees; shifts no longer require it afterwards
     */
    public function delete($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $id = (int)($params['id'] ?? 0);
        $stmt = $this->db->prepare("SELECT name FROM qualifications WHERE id = ?");
        $stmt->execute([$id]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            $this->fail(t('qualifications.not_found'), 404);
        }
        $this->db->prepare("DELETE FROM qualifications WHERE id = ?")->execute([$id]);
        $this->auditLog('qualification_delete', 'qualification', (string)$id, (string)$name);
        return $this->ok();
    }
}
