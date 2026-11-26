<?php
/**
 * SettingsController: settings endpoints (general, mail, lead labels, branding, shifts)
 */
class SettingsController extends BaseController {
    /**
     * Settings of the section general that GET/PUT /settings/general read and
     * write (security, working time, invitations, address for mail links).
     * GET is open to area managers, PUT to admins. The other general keys have
     * their own endpoints (branding, lead labels, logo, audit log, data
     * cleanup, team link) or are internal; a new key goes into one of the two
     * on purpose (ConfigValidationTest::testEveryGeneralKeyHasAnOwner).
     */
    private const GENERAL_KEYS = [
        'session_lifetime', 'session_idle_timeout',
        'password_min_length', 'max_login_attempts', 'lockout_duration',
        'breaks_check', 'break_after_6h', 'break_after_9h',
        'rest_period_check', 'rest_period_hours',
        'max_daily_hours_check', 'max_daily_hours',
        'max_weekly_hours_check', 'max_weekly_hours',
        'auto_send_invitation_email', 'app_url',
    ];

    /** Favicon generated from the logo (kept with the uploads so an update does not overwrite it) */
    private const FAVICON = __DIR__ . '/../../public/uploads/logo/favicon.png';

    
    /** GET /settings/mail */
    public function getMail($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN);
        return $this->ok(Settings::forDisplay($this->db, 'mail'));
    }

    /** PUT /settings/mail (admin only) */
    public function updateMail($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_smtp'));

        $input = $this->body();
        $fields = ['enabled', 'host', 'port', 'encryption', 'username', 'from_email', 'from_name'];
        // Settings::save validates each value by key
        $values = array_intersect_key($this->input, array_flip($fields));
        // Without complete details, sending could be switched on and then fail
        // everywhere while saving still succeeds
        if ($input->string('enabled', '0') === '1'
            && (trim($input->string('host')) === '' || !filter_var($input->string('from_email'), FILTER_VALIDATE_EMAIL))) {
            $this->fail(t('settings.smtp_incomplete'), 400);
        }
        // The password comes back as ******** as long as it is not changed
        $password = $input->string('password', '********');
        if ($password !== '********') {
            $values['password'] = $password === '' ? '' : EmailService::encryptPassword($password);
        }

        $saved = $this->saveSettings('mail', $values, [...$fields, 'password']);
        $this->auditLog('settings_mail_update', 'settings', 'mail', t('audit.mail_settings'), null, $saved);
        return $this->ok();
    }
    
    /** GET /settings/mail-notifications: notification addresses */
    public function getMailNotifications($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::PLANNER_ROLES);
        $smtp = Settings::all($this->db, 'mail');
        return $this->ok([
            'notify_leave' => $smtp['notify_leave'],
            'notify_schedule' => $smtp['notify_schedule']
        ]);
    }

    /** PUT /settings/mail-notifications (admin only); empty = off */
    public function updateMailNotifications($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_notifications'));
        $saved = $this->saveSettings('mail', $this->input, ['notify_leave', 'notify_schedule']);
        $this->auditLog('settings_mail_notifications_update', 'settings', 'mail', t('audit.mail_notifications'), null, $saved);
        return $this->ok();
    }

    
    /** GET /settings/lead-labels */
    public function getLeadLabels($params = []): ApiResponse {
        return $this->ok(lead_labels($this->db));
    }
    
    /** PUT /settings/lead-labels (admin only) */
    public function updateLeadLabels($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_lead_labels'));

        // Only the labels sent change
        $input = $this->body();
        $values = [];
        foreach (['singular', 'short', 'plural'] as $form) {
            if ($input->has($form)) {
                $values["lead_label_$form"] = $input->string($form);
            }
        }
        $labels = $this->saveSettings('general', $values);
        $this->auditLog('settings_lead_labels_update', 'settings', 'lead_labels', t('audit.lead_labels'), null, $labels);
        return $this->ok();
    }
    
    /** GET /settings/branding (public, no auth) */
    public function getBranding($params = []): ApiResponse {
        $general = Settings::all($this->db, 'general');
        return $this->ok([
            'app_name' => $general['app_name'],
            'app_logo' => $general['app_logo'],
            'primary_color' => $general['primary_color'],
            'source_url' => $general['source_url'],
            'simple_mode' => $general['simple_mode'] === '1',
            'setup_completed' => $general['setup_completed'] === '1',
            // Only whether mail is set up: the login page hides "forgot password" without it
            'mail_enabled' => EmailService::isEmailEnabled($this->db),
        ]);
    }

    /** PUT /settings/branding (admin only) */
    public function updateBranding($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_branding'));
        // The address is shown as a link on every page: only http(s), no javascript:
        // Empty (or null) hides the link
        $sourceUrl = $this->body()->string('source_url');
        if ($sourceUrl !== '' && !preg_match('#^https?://[^\s<>"\']+$#i', $sourceUrl)) {
            $this->fail(t('settings.source_url_invalid'), 400);
        }
        // Settings::save validates the other values by key
        $saved = $this->saveSettings('general', $this->input,
            ['app_name', 'primary_color', 'source_url', 'simple_mode', 'setup_completed']);
        $this->auditLog('settings_branding_update', 'settings', 'branding', t('audit.branding'), null, $saved);
        return $this->ok();
    }

    /** Allowed logo formats (detected MIME type) and their file extension */
    private const LOGO_EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/svg+xml' => 'svg',
        'image/webp' => 'webp',
    ];

    /**
     * An SVG logo must not run or load anything: no scripts (also with a
     * namespace prefix like <s:script>), no event handlers, no javascript:
     * references, no embedded documents (foreignObject, iframe, embed,
     * object), no entities, no stylesheet instruction (XSLT can create
     * scripts) and no PHP.
     */
    private static function isSafeSvg(string $svg): bool {
        // Resolve character references (&#106;avascript:) and whitespace (java script:) like the browser does
        $text = html_entity_decode($svg, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = preg_replace('/[\x00-\x20]+/', '', $text) ?? '';
        return !preg_match('/<!ENTITY|<\?(php|=|xml-stylesheet)|<\s*xsl:/i', $svg)
            && !preg_match('/<\s*([\w.-]+:)?(script|foreignObject|iframe|embed|object)\b/i', $text)
            && !preg_match('/(^|[\s"\'\/:])on[\w-]+\s*=/i', $text)
            && stripos($compact, 'javascript:') === false;
    }

    /** POST /settings/logo (admin only) */
    public function uploadLogo($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_logo'));
        
        if (!isset($_FILES['logo']) || $_FILES['logo']['error'] !== UPLOAD_ERR_OK) {
            $errorMessages = [
                UPLOAD_ERR_INI_SIZE => t('settings.upload_ini_size'),
                UPLOAD_ERR_FORM_SIZE => t('settings.upload_form_size'),
                UPLOAD_ERR_PARTIAL => t('settings.upload_partial'),
                UPLOAD_ERR_NO_FILE => t('settings.upload_no_file'),
                UPLOAD_ERR_NO_TMP_DIR => t('settings.upload_no_tmp_dir'),
                UPLOAD_ERR_CANT_WRITE => t('settings.upload_cant_write'),
                UPLOAD_ERR_EXTENSION => t('settings.upload_extension')
            ];
            $errorCode = $_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE;
            $this->fail($errorMessages[$errorCode] ?? t('settings.upload_failed'), 400);
        }

        $file = $_FILES['logo'];

        // At most 2 MB
        $maxSize = 2 * 1024 * 1024;
        if ($file['size'] > $maxSize) {
            $this->fail(t('settings.logo_too_large'), 400);
        }

        // The extension follows the detected content, not the file name: a PNG
        // named .svg becomes logo.png, an SVG becomes logo.svg only after the check
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        $extension = self::LOGO_EXTENSIONS[$mimeType] ?? null;
        if ($extension === null) {
            $this->fail(t('settings.logo_type_invalid'), 400);
        }

        if ($extension === 'svg' && !self::isSafeSvg((string)file_get_contents($file['tmp_name']))) {
            $this->fail(t('settings.logo_svg_unsafe'), 400);
        }

        // 0750: not readable for other users
        $uploadDir = $this->logoDir();
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0750, true);
        }

        // Save the new file under a temporary name first: if that fails, the
        // previous logo stays in place
        $tempFile = $uploadDir . 'upload-' . bin2hex(random_bytes(8)) . '.' . $extension;
        if (!$this->moveUpload($file['tmp_name'], $tempFile)) {
            $this->fail(t('settings.logo_save_failed'), 500);
        }

        // Remove the previous logo and its favicon; an SVG creates no new favicon
        $favicon = $uploadDir . basename(self::FAVICON);
        foreach (array_merge(glob($uploadDir . 'logo.*') ?: [], is_file($favicon) ? [$favicon] : []) as $old) {
            unlink($old);
        }

        $newFilename = 'logo.' . $extension;
        $targetPath = $uploadDir . $newFilename;
        if (!rename($tempFile, $targetPath)) {
            @unlink($tempFile);
            $this->fail(t('settings.logo_save_failed'), 500);
        }

        $this->generateFavicon($targetPath, $mimeType);

        // Stored relative to public/
        $relativePath = 'uploads/logo/' . $newFilename;
        Settings::save($this->db, 'general', ['app_logo' => $relativePath]);
        $this->auditLog('logo_upload', 'settings', 'branding', t('audit.logo'), null, ['file' => $relativePath, 'size' => (int)$file['size']]);

        return $this->ok(['path' => $relativePath]);
    }

    /** Folder of the uploaded logo and its favicon (replaceable in tests) */
    protected function logoDir(): string {
        return dirname(self::FAVICON) . '/';
    }

    /** Moves the uploaded file (replaceable in tests, where nothing is uploaded) */
    protected function moveUpload(string $from, string $to): bool {
        return move_uploaded_file($from, $to);
    }

    /** DELETE /settings/logo (admin only) */
    public function deleteLogo($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_logo_delete'));
        
        $logo = Settings::get($this->db, 'general', 'app_logo');
        if ($logo !== '') {
            // Path is relative to public/
            $filePath = __DIR__ . '/../../public/' . $logo;
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }

        if (file_exists(self::FAVICON)) {
            unlink(self::FAVICON);
        }

        Settings::save($this->db, 'general', ['app_logo' => '']);
        $this->auditLog('logo_delete', 'settings', 'branding', t('audit.logo'));

        return $this->ok();
    }

    /** Creates a 32x32 PNG favicon from the logo */
    private function generateFavicon($logoPath, $mimeType) {
        // SVG cannot easily be converted
        if ($mimeType === 'image/svg+xml') {
            return;
        }

        if (!function_exists('imagecreatetruecolor')) {
            error_log('GD library not available for favicon generation');
            return;
        }

        try {
            $sourceImage = null;
            switch ($mimeType) {
                case 'image/png':
                    $sourceImage = @imagecreatefrompng($logoPath);
                    break;
                case 'image/jpeg':
                case 'image/jpg':
                    $sourceImage = @imagecreatefromjpeg($logoPath);
                    break;
                case 'image/webp':
                    if (function_exists('imagecreatefromwebp')) {
                        $sourceImage = @imagecreatefromwebp($logoPath);
                    }
                    break;
            }

            if (!$sourceImage) {
                error_log('Could not load image for favicon generation: ' . $logoPath);
                return;
            }

            $origWidth = imagesx($sourceImage);
            $origHeight = imagesy($sourceImage);

            $faviconSize = 32;
            $favicon = imagecreatetruecolor($faviconSize, $faviconSize);

            // Keep PNG transparency
            imagealphablending($favicon, false);
            imagesavealpha($favicon, true);
            $transparent = imagecolorallocatealpha($favicon, 0, 0, 0, 127);
            imagefill($favicon, 0, 0, $transparent);

            // Keep the aspect ratio and center the image
            $ratio = min($faviconSize / $origWidth, $faviconSize / $origHeight);
            $newWidth = (int)($origWidth * $ratio);
            $newHeight = (int)($origHeight * $ratio);
            $offsetX = (int)(($faviconSize - $newWidth) / 2);
            $offsetY = (int)(($faviconSize - $newHeight) / 2);

            imagecopyresampled(
                $favicon, $sourceImage,
                $offsetX, $offsetY, 0, 0,
                $newWidth, $newHeight, $origWidth, $origHeight
            );

            // Saved next to the logo; public/favicon.php serves it
            imagepng($favicon, self::FAVICON, 9);
            // No imagedestroy(): no effect since PHP 8, deprecated (warning) as of 8.5

        } catch (\Exception $e) {
            error_log('Favicon generation error: ' . $e->getMessage());
        }
    }

    /** POST /settings/favicon: regenerate the favicon from the existing logo (admin only) */
    public function regenerateFavicon($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_favicon'));
        
        $logo = Settings::get($this->db, 'general', 'app_logo');
        if ($logo === '') {
            $this->fail(t('settings.logo_missing'), 400);
        }

        $logoPath = __DIR__ . '/../../public/' . $logo;
        if (!file_exists($logoPath)) {
            $this->fail(t('settings.logo_file_missing'), 404);
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $logoPath);

        $this->generateFavicon($logoPath, $mimeType);

        if (file_exists(self::FAVICON)) {
            return $this->ok(['message' => t('settings.favicon_created')]);
        } else {
            $this->fail(t('settings.favicon_failed'), 500);
        }
    }

    /** GET /settings/password-requirements */
    public function getPasswordRequirements($params = []): ApiResponse {
        return $this->ok([
            'password_min_length' => (int)Settings::get($this->db, 'general', 'password_min_length'),
            'require_uppercase' => true,
            'require_lowercase' => true,
            'require_number' => true,
            'require_special_char' => true,
            'no_username_match' => true
        ]);
    }
    
    /** GET /settings/general */
    public function getGeneral($params = []): ApiResponse {
        $user = $this->requireAuth();
        // Area managers may read too (working time rules of the planner)
        $this->requireRole($user, self::SCHEDULING_ROLES);
        return $this->ok(array_intersect_key(Settings::all($this->db, 'general'), array_flip(self::GENERAL_KEYS)));
    }
    
    /** PUT /settings/general (admin only) */
    public function updateGeneral($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_general'));
        $saved = $this->saveSettings('general', $this->input, self::GENERAL_KEYS);
        if ($saved) {
            $this->auditLog('settings_general_update', 'settings', 'general', t('audit.general_settings'), null, $saved);
        }
        return $this->ok(['updated_keys' => array_keys($saved)]);
    }
    
    /** GET /settings/shifts: weekend and night shift settings */
    public function getShifts($params = []): ApiResponse {
        // Every signed-in role may read (config.js loads it at startup)
        $this->requireAuth();
        return $this->ok(Settings::all($this->db, 'shifts'));
    }
    
    /** PUT /settings/shifts: weekend, night and holiday rules (admin only); only the values sent change */
    public function updateShifts($params = []): ApiResponse {
        $user = $this->requireAuth();
        $this->requireRole($user, self::ADMIN, t('settings.admin_only_shifts'));
        $saved = $this->saveSettings('shifts', $this->input);
        $this->auditLog('settings_shifts_update', 'settings', 'shifts', t('audit.shift_rules'), null, $saved);
        // The state determines the public holidays and thus the leave days
        $recalculated = array_key_exists('state', $saved) ? (new LeaveAllowanceService($this->db))->recalculateDays(t('audit.recalc_state_changed'), $this->currentUser()) : 0;
        return $this->ok(['recalculated' => $recalculated]);
    }
}
