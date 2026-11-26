<?php
/**
 * Administration of the info display: settings (PIN, allowed IPs, display) and
 * access tokens. Admin and planner only.
 */
class DisplayAdminController extends BaseController {

    /**
     * GET /settings/display
     * Display settings. PIN and allowed addresses only for admins; planners
     * only learn whether a PIN is set.
     */
    public function getSettings($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $config = (new DisplayDataService($this->db))->getAllConfig();
        $config['pin_set'] = $config['pin'] !== '';
        if ($user['role'] !== 'admin') {
            unset($config['pin'], $config['allowed_ips']);
        }
        return $this->ok($config);
    }

    /**
     * PUT /settings/display
     * Save the display settings (admin)
     */
    public function updateSettings($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $data = new DisplayDataService($this->db);
        // raw(): only text counts as an IP list (not even a number), with its own message
        $allowedIps = $this->body()->raw('allowed_ips') ?? '';
        if (!is_string($allowedIps)) {
            $this->fail(t('display.ip_list_invalid'), 400);
        }
        $invalid = IpList::firstInvalidEntry($allowedIps);
        if ($invalid !== null) {
            $this->fail(t('display.ip_invalid', ['entry' => $invalid]), 400);
        }

        // PIN only with an IP restriction. A field that is not sent keeps its stored
        // value, so a PUT with only the PIN works against the stored address list.
        if ($this->body()->given('pin') || $this->body()->given('allowed_ips')) {
            $pinCode = $this->body()->given('pin') ? $this->body()->string('pin') : $data->getConfig('pin');
            $ipList = $this->body()->given('allowed_ips') ? $allowedIps : $data->getConfig('allowed_ips');
            if (trim($pinCode) !== '' && trim($ipList) === '') {
                $this->fail(t('display.pin_requires_ip_restriction'), 400);
            }
        }

        // A new PIN or IP restriction (also clearing it with null) ends existing PIN sessions,
        // but only once the new values have been saved successfully
        $changed = false;
        foreach (['pin', 'allowed_ips'] as $key) {
            if ($this->body()->given($key)
                && $this->body()->string($key) !== $data->getConfig($key)) {
                $changed = true;
            }
        }

        // The PIN has 6 to 8 digits (schema rule 'pin')
        $saved = $this->saveSettings('display', $this->input);
        if ($changed) {
            $this->db->exec("DELETE FROM display_sessions WHERE display_token_id IS NULL AND user_id IS NULL");
        }
        $this->auditLog('settings_display_update', 'settings', 'display', t('audit.display_settings'), null,
            array_diff_key($saved, ['pin' => true]) + (isset($saved['pin']) ? ['pin' => $saved['pin'] !== '' ? 'gesetzt' : 'entfernt'] : []));
        return $this->ok();
    }

    // ==========================================
    // TOKEN ADMINISTRATION (admin)
    // ==========================================

    /**
     * GET /display/tokens
     * All display tokens. The token itself is stored only as a hash and shown
     * once when it is created.
     */
    public function getTokens($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $stmt = $this->db->query("
            SELECT id, name, area_ids, mode, theme,
                   created_at, expires_at, last_used, active
            FROM display_tokens
            ORDER BY created_at DESC, id DESC
        ");

        return $this->ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private const VIEWS = ['in_house', 'today', 'week'];
    private const THEMES = ['auto', 'light', 'dark'];

    /**
     * Id and name of the display token from the address, 404 if it does not exist
     *
     * @return array{0: int, 1: string}
     */
    private function tokenFromPath(array $params): array {
        $id = filter_var($params['id'] ?? '', FILTER_VALIDATE_INT);
        $stmt = $this->db->prepare("SELECT name FROM display_tokens WHERE id = ?");
        $stmt->execute([$id === false ? 0 : $id]);
        $name = $stmt->fetchColumn();
        if ($id === false || $name === false) {
            $this->fail(t('display.token_not_found'), 404);
        }
        return [(int)$id, (string)$name];
    }

    /**
     * POST /display/tokens
     * Create a display token: name, optional area_ids (list), mode, theme
     * (if omitted, the display settings apply) and expires_in_days.
     * The answer carries the token and its address; only its hash is stored.
     */
    public function createToken($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);

        $name = trim($this->body()->string('name'));
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail(t('display.token_name_invalid'), 400);
        }
        $areaIds = AreaScope::areaIdsFromInput($this->db, $this->body()->raw('area_ids'));
        $mode = $this->body()->string('mode');
        $theme = $this->body()->string('theme');
        if (($mode !== '' && !in_array($mode, self::VIEWS, true))
            || ($theme !== '' && !in_array($theme, self::THEMES, true))) {
            $this->fail(t('display.view_invalid'), 400);
        }
        $days = $this->body()->int('expires_in_days', null, 1, 3650);
        // UTC like all other token timestamps
        $expiresAt = $days !== null ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null;

        $token = bin2hex(random_bytes(32));
        $this->db->prepare("
            INSERT INTO display_tokens (token, name, area_ids, mode, theme, expires_at)
            VALUES (?, ?, ?, ?, ?, ?)
        ")->execute([Auth::tokenHash($token), $name, $areaIds ? json_encode($areaIds) : null, $mode ?: null, $theme ?: null, $expiresAt]);
        $id = (int)$this->db->lastInsertId();

        $this->auditLog('display_token_create', 'display', (string)$id, $name, null,
            ['area_ids' => $areaIds, 'valid_until' => $expiresAt]);

        // The token travels in the fragment: browsers do not send it to the server,
        // so it does not end up in access logs or referrers
        return $this->ok([
            'id' => $id,
            'token' => $token,
            'url' => Auth::urlFromRequest() . '/display.html#token=' . $token,
            'name' => $name
        ]);
    }

    /**
     * DELETE /display/tokens/{id}
     * Deactivate a display token
     */
    public function deleteToken($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);
        [$id, $name] = $this->tokenFromPath($params);

        $this->db->prepare("UPDATE display_tokens SET active = 0 WHERE id = ?")->execute([$id]);
        $this->auditLog('display_token_delete', 'display', (string)$id, $name);

        return $this->ok();
    }

    /**
     * PUT /display/tokens/{id}
     * Activate or deactivate a display token ({"active": true|false})
     */
    public function updateToken($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);
        [$id, $name] = $this->tokenFromPath($params);

        $active = $this->body()->bool('active', true);
        $this->db->prepare("UPDATE display_tokens SET active = ? WHERE id = ?")->execute([(int)$active, $id]);
        $this->auditLog('display_token_update', 'display', (string)$id, $name, null, ['active' => $active]);

        return $this->ok();
    }
}
