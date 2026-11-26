<?php
/**
 * Exports: print views of the week (exports/), calendar files (ICS) and
 * short-lived export tokens for links from the UI
 */
class ExportController extends BaseController {
    /**
     * Managing roles see the schedule of all employees even before the
     * release, everyone else sees a week only after its release, as in the portal.
     */
    private function requireReleased(array $user, int $year, int $week): void {
        if (in_array($user['role'], self::MANAGING_ROLES, true)) {
            return;
        }
        if (!(new WeekReleaseService($this->db))->isReleasedAnywhere($year, $week)) {
            $this->fail(t('exports.week_not_released'), 403);
        }
    }

    /**
     * POST /export-token
     * Creates a short-lived export token bound to a scope, so that export URLs
     * never contain session tokens.
     */
    public function createExportToken($params = []): ApiResponse {
        $user = $this->requireAuth();

        // Export routes only; a free scope like "/" would have applied to every
        // route that takes a token in the URL (display, backup)
        $scope = $this->body()->string('scope');
        if (!preg_match('#^/?export/(employees|areas|timeline|ics|ics-bulk)/#', $scope)) {
            $this->fail(t('exports.scope_invalid'), 400);
        }

        $token = bin2hex(random_bytes(32));
        $ttl = 300; // seconds

        try {
            // Clean up expired tokens
            $this->db->exec("DELETE FROM export_tokens WHERE expires_at < datetime('now')");

            $stmt = $this->db->prepare("
                INSERT INTO export_tokens (token, user_id, scope, expires_at)
                VALUES (?, ?, ?, datetime('now', '+' || ? || ' seconds'))
            ");
            $stmt->execute([Auth::tokenHash($token), $user['id'], $scope, $ttl]);

            return $this->ok([
                'token' => $token,
                'expires_in' => $ttl,
                'scope' => $scope
            ]);
        } catch (PDOException $e) {
            error_log("createExportToken error: " . $e->getMessage());
            $this->fail(t('exports.token_failed'), 500);
        }
    }
    
    /**
     * Renders an export template (exports/*.php) into an HTML response.
     *
     * @param array<string, mixed> $vars Variables the template uses
     */
    private static function html(string $template, array $vars): ApiResponse {
        unset($vars['this']);
        $render = static function (string $__template, array $__vars): string {
            extract($__vars);
            ob_start();
            try {
                include $__template;
            } finally {
                $output = (string)ob_get_clean();
            }
            return $output;
        };
        $html = $render($template, $vars);
        // Own policy: styles only from this page's nonce'd blocks, the print script from
        // the app; public/.htaccess leaves export responses to this header
        return ApiResponse::content($html, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'nonce-" . ExportHtml::nonce() . "'; "
                . "script-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
        ]);
    }

    /**
     * Audit entry for an export with data of others (managing roles; an
     * employee exporting the own week is not logged). Only kind and counts.
     */
    private function logExport(array $user, string $kind, int $year, int $week, array $data = []): void {
        if (in_array($user['role'], self::MANAGING_ROLES, true)) {
            AuditService::logWeek($this->db, $user, 'export_download', 'export', $year, $week, ['kind' => $kind] + $data);
        }
    }

    /** Security headers for exports: no token leaks through referrer or caches */
    private function setExportSecurityHeaders() {
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
    }

    /**
     * GET /export/ics/{employee_id}?year=&week=
     * Calendar file of one week for one employee
     */
    public function exportICS($params = []): ApiResponse {
        $this->setExportSecurityHeaders();
        $user = $this->requireAuth();
        $employeeId = (string)($params['employee_id'] ?? '');
        [$year, $week] = $this->week($this->query()->raw('year'), $this->query()->raw('week'));

        // Employees only their own week, and only after the release
        if ($user['role'] === 'employee' && $user['employee_id'] !== $employeeId) {
            $this->fail(t('exports.forbidden'), 403);
        }
        if ($user['role'] === 'area_manager' && $user['employee_id'] !== $employeeId) {
            $this->scope($user)->requireEmployee($employeeId);
        }
        $this->requireReleased($user, $year, $week);

        // Before the release only schedulers see the shifts, area managers those of their areas
        $beforeRelease = in_array($user['role'], self::MANAGING_ROLES, true) ? $this->scope($user)->allowedAreas() : [];
        $calendar = (new CalendarService($this->db))->week($employeeId, $year, $week, $beforeRelease);
        if ($calendar === null) {
            $this->fail(t('common.employee_not_found'), 404);
        }

        $stmt = $this->db->prepare("SELECT name FROM employees WHERE id = ?");
        $stmt->execute([$employeeId]);
        $name = self::fileName((string)$stmt->fetchColumn());
        $this->logExport($user, 'ics', $year, $week, ['employee_id' => $employeeId]);
        return ApiResponse::content($calendar->text(), [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="schichten_' . $name . '_KW' . $week . '_' . $year . '.ics"',
        ]);
    }

    /**
     * GET /export/ics-bulk/{year}/{week}
     * ZIP with one calendar file per scheduled employee
     */
    public function exportICSBulk($params = []): ApiResponse {
        $this->setExportSecurityHeaders();
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        [$year, $week] = $this->week($params['year'] ?? null, $params['week'] ?? null);
        if (!$this->zipAvailable()) {
            $this->fail(t('exports.zip_unavailable'), 500, 'zip_unavailable');
        }

        $service = new CalendarService($this->db);
        $file = tempnam(sys_get_temp_dir(), 'ownshift_ics_');
        if ($file !== false) {
            // Clean up even after errors and aborted downloads
            register_shutdown_function(function () use ($file) {
                if (is_file($file)) {
                    unlink($file);
                }
            });
        }
        $zip = new ZipArchive();
        if ($file === false || $zip->open($file, ZipArchive::OVERWRITE) !== true) {
            $this->fail(t('exports.zip_failed'), 500);
        }
        $names = [];
        foreach ($service->scheduledEmployees($year, $week) as $employee) {
            $calendar = $service->week($employee['id'], $year, $week);
            if ($calendar === null) {
                continue;
            }
            $name = self::fileName($employee['name']);
            // Do not overwrite employees with the same name
            $names[$name] = ($names[$name] ?? 0) + 1;
            $zip->addFromString($name . ($names[$name] > 1 ? '_' . $names[$name] : '') . '.ics', $calendar->text());
        }
        $zip->close();

        if (!$names) {
            $this->fail(t('exports.nobody_planned'), 404);
        }
        $this->logExport($user, 'ics_bulk', $year, $week, ['files' => array_sum($names)]);

        return ApiResponse::file($file, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="dienstplan_KW' . str_pad((string)$week, 2, '0', STR_PAD_LEFT) . '_' . $year . '.zip"',
        ]);
    }

    /** PHP extension zip (ZipArchive); some web hosts do not offer it */
    protected function zipAvailable(): bool {
        return class_exists('ZipArchive');
    }

    /**
     * File name without special characters: umlauts spelled out, accents
     * removed (Ayşe → Ayse, José → Jose), anything else as "_".
     */
    private static function fileName(string $name): string {
        $name = strtr($name, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss',
            // Letters that cannot be decomposed into base letter and accent
            'æ' => 'ae', 'Æ' => 'Ae', 'œ' => 'oe', 'Œ' => 'Oe', 'ø' => 'o', 'Ø' => 'O',
            'ł' => 'l', 'Ł' => 'L', 'đ' => 'd', 'Đ' => 'D', 'ı' => 'i',
        ]);
        // é, ş, ñ: decompose into base letter and accent, drop the accent (without intl it stays "_")
        if (class_exists('Normalizer')) {
            $name = (string)preg_replace('/\p{Mn}+/u', '', (string)Normalizer::normalize($name, Normalizer::FORM_D));
        }
        return trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '_', $name), '_') ?: 'mitarbeiter';
    }

    /**
     * Week data for a print view. Schedulers see the shifts even before the
     * release, area managers only their areas. Notes follow the same rule as
     * in communication.
     */
    private function exportData(array $user, array $params): ExportData {
        [$year, $week] = $this->week($params['year'] ?? null, $params['week'] ?? null);
        $managedAreas = $this->scope($user)->allowedAreas();
        return new ExportData(
            $this->db,
            $year,
            $week,
            $managedAreas,
            in_array($user['role'], self::MANAGING_ROLES, true),
            MessageVisibility::condition($this->db, $user, in_array($user['role'], self::SCHEDULING_ROLES, true), $managedAreas)
        );
    }

    /** Display switch of the print views: shift names and area colors (on by default) */
    private function displaySwitch(string $name): bool {
        return $this->query()->string($name, '1') !== '0';
    }

    /**
     * GET /export/employees/{year}/{week}
     * Week plan per employee: managing roles all, area managers those of their
     * areas, everyone else only themselves
     */
    public function exportEmployees($params = []): ApiResponse {
        $this->setExportSecurityHeaders();
        $user = $this->requireAuth();
        $data = $this->exportData($user, $params);
        $this->requireReleased($user, $data->year(), $data->week());

        if (in_array($user['role'], self::MANAGING_ROLES, true)) {
            $values = [];
            $visible = ['1 = 1' . $this->scope($user)->employeeSql('m.id', $values), $values];
            if ($user['role'] === 'area_manager' && !empty($user['employee_id'])) {
                $visible = ["m.id = ? OR ({$visible[0]})", array_merge([$user['employee_id']], $values)];
            }
        } else {
            $visible = ['m.id = ?', [$this->scope($user)->ownEmployeeId()]];
        }
        $employees = $data->employees($visible);

        // Schedulers see colleagues and shift lead, everyone else according to the calendar settings
        $calendar = (new CalendarService($this->db))->settings();
        $scheduling = in_array($user['role'], self::SCHEDULING_ROLES, true);
        $showColleagues = $scheduling || $calendar['show_colleagues'] === '1';
        $showLead = $scheduling || $calendar['show_lead'] === '1';
        $showShiftNames = $this->displaySwitch('show_names');
        $showColors = $this->displaySwitch('show_colors');
        $this->logExport($user, 'employees', $data->year(), $data->week(), ['employees' => count($employees)]);

        return self::html(__DIR__ . '/../../exports/export_pdf_mitarbeiter.php', get_defined_vars());
    }

    /**
     * GET /export/areas/{year}/{week}
     * Schedule by day, areas as rows
     */
    public function exportAreas($params = []): ApiResponse {
        $this->setExportSecurityHeaders();
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);
        $data = $this->exportData($user, $params);
        $showShiftNames = $this->displaySwitch('show_names');
        $showColors = $this->displaySwitch('show_colors');
        $this->logExport($user, 'areas', $data->year(), $data->week());

        return self::html(__DIR__ . '/../../exports/export_pdf.php', get_defined_vars());
    }

    /**
     * GET /export/timeline/{year}/{week}
     * Week overview as a timeline
     */
    public function exportTimeline($params = []): ApiResponse {
        $this->setExportSecurityHeaders();
        $user = $this->requireAuth();
        $this->requireRole($user, self::MANAGING_ROLES);
        $data = $this->exportData($user, $params);
        $showShiftNames = $this->displaySwitch('show_names');
        $showColors = $this->displaySwitch('show_colors');
        $this->logExport($user, 'timeline', $data->year(), $data->week());

        return self::html(__DIR__ . '/../../exports/export_pdf_timeline.php', get_defined_vars());
    }
}
