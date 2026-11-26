<?php
/**
 * First installation setup
 *
 * On the first call creates the database and the first administrator and
 * then removes itself (if that fails, please delete it by hand).
 */

// Time zone as in api/bootstrap.php: the migrations store their execution
// time in local time, the version history compares with it
date_default_timezone_set('Europe/Berlin');

// t() for the texts of this page (api/lang/de/setup.php)
require_once __DIR__ . '/../api/helpers/functions.php';

/** PHP extensions OwnShift needs (as listed in the README) */
const REQUIRED_EXTENSIONS = ['pdo_sqlite', 'openssl', 'mbstring'];

/**
 * What the server needs at least: PHP 8.3 with the required extensions,
 * SQLite 3.24 or newer (UPSERT) with JSON functions
 *
 * @return list<string> error messages, empty if everything is fine
 */
function requirements(): array {
    if (version_compare(PHP_VERSION, '8.3.0', '<')) {
        return [t('setup.php_too_old', ['version' => PHP_VERSION])];
    }
    $problems = [];
    foreach (REQUIRED_EXTENSIONS as $extension) {
        // mb_strlen as well: hosts can disable single functions
        if (!extension_loaded($extension) || ($extension === 'mbstring' && !function_exists('mb_strlen'))) {
            $problems[] = t('setup.extension_missing', ['name' => $extension]);
        }
    }
    // The SQLite checks below need pdo_sqlite
    if (!extension_loaded('pdo_sqlite')) {
        return $problems;
    }
    $db = new PDO('sqlite::memory:');
    $version = (string)$db->query('SELECT sqlite_version()')->fetchColumn();
    if (version_compare($version, '3.24.0', '<')) {
        $problems[] = t('setup.sqlite_too_old', ['version' => $version]);
    }
    try {
        $db->query("SELECT json_valid('[]')");
    } catch (PDOException $e) {
        $problems[] = t('setup.sqlite_json_missing');
    }
    return $problems;
}

// Already installed?
$db_file = __DIR__ . '/../data/dienstplan.db';
if (file_exists($db_file) && filesize($db_file) > 0) {
    // Do users exist?
    try {
        $db = new PDO('sqlite:' . $db_file);
        $count = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
        if ($count > 0) {
            die(t('setup.already_installed_delete'));
        }
    } catch (Exception $e) {
        // Database exists but has no users table: go on
    }
}

// Handle the form
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $password_confirm = $_POST['password_confirm'] ?? '';
    $errors = requirements();

    // Missing requirements first: the checks below need mbstring
    if ($errors === [] && strlen($username) < 3) {
        $errors[] = t('setup.username_too_short');
    }
    // The same rules as in the application (default minimum length 8)
    require_once __DIR__ . '/../api/core/Auth.php';
    $ruleError = $errors === [] ? Auth::passwordRuleError($password, $username, 8) : null;
    if ($ruleError !== null) {
        $errors[] = $ruleError;
    }
    if ($password !== $password_confirm) {
        $errors[] = t('setup.passwords_differ');
    }

    if (empty($errors)) {
        try {
            // Initialize the database (without loading Auth)
            $db_file = __DIR__ . '/../data/dienstplan.db';
            $data_dir = __DIR__ . '/../data';

            // Is the data directory writable?
            if (!is_writable($data_dir)) {
                throw new Exception(t('setup.data_dir_not_writable', ['dir' => $data_dir]));
            }

            $db = new PDO('sqlite:' . $db_file);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $db->exec('PRAGMA journal_mode=WAL');
            $db->exec('PRAGMA busy_timeout=10000');

            // Load the MigrationManager and run the migrations
            require_once __DIR__ . '/../api/core/MigrationManager.php';
            $migrationManager = new MigrationManager($db, __DIR__ . '/../migrations', $db_file);
            $result = $migrationManager->runMigrations();
            if (!$result['success']) {
                throw new Exception($result['message'] . ' ' . ($result['failed'][0]['error'] ?? ''));
            }

            // Create the admin
            $userId = 'admin-' . bin2hex(random_bytes(8));
            // Only if there is no user yet: two simultaneous calls must not both
            // create an administrator
            $stmt = $db->prepare("
                INSERT INTO users (id, username, password_hash, role, active, must_change_password)
                SELECT ?, ?, ?, 'admin', 1, 0
                WHERE NOT EXISTS (SELECT 1 FROM users)
            ");
            $stmt->execute([$userId, $username, password_hash($password, PASSWORD_DEFAULT)]);
            if ($stmt->rowCount() !== 1) {
                die(t('setup.already_installed'));
            }

            // Restrictive permissions for the database files
            chmod($db_file, 0600);
            if (file_exists($db_file . '-wal')) chmod($db_file . '-wal', 0600);
            if (file_exists($db_file . '-shm')) chmod($db_file . '-shm', 0600);

            // Block the setup script in .htaccess (additional protection for Apache)
            $htaccess = __DIR__ . '/.htaccess';
            if (file_exists($htaccess)) {
                $content = file_get_contents($htaccess);
                if (strpos($content, 'setup.php') === false) {
                    $block = "\n# Setup script blocked after installation\n<Files \"setup.php\">\n    Require all denied\n</Files>\n";
                    file_put_contents($htaccess, $content . $block);
                }
            }

            // Remove the setup script (protection for all server types)
            $removed = @unlink(__FILE__);

            $success = true;
        } catch (Exception $e) {
            $errors[] = t('setup.setup_error', ['message' => $e->getMessage()]);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <title><?= t('setup.title') ?></title>
    <link rel="stylesheet" href="css/pages/setup.css">
</head>
<body>
    <div class="container">
        <h1><?= t('setup.title') ?></h1>
        <p class="subtitle"><?= t('setup.subtitle') ?></p>

        <?php if (!empty($success)): ?>
            <div class="success">
                <strong><?= t('setup.done') ?></strong><br><br>
                <a href="login.html"><?= t('setup.to_login') ?> &rarr;</a>
            </div>
            <?php if (empty($removed)): ?>
            <div class="warning">
                <strong><?= t('setup.important') ?></strong> <?= t('setup.not_removed', ['file' => '<code>setup.php</code>']) ?>
            </div>
            <?php endif; ?>
        <?php else: ?>
            <?php $errors = $errors ?? requirements(); ?>
            <?php if (!empty($errors)): ?>
                <div class="error">
                    <?php foreach ($errors as $e): ?>
                        &bull; <?= htmlspecialchars($e) ?><br>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="POST">
                <label for="setup-username"><?= t('setup.username') ?></label>
                <input type="text" id="setup-username" name="username" autocomplete="username" value="<?= htmlspecialchars($username ?? 'admin') ?>" required>

                <label for="setup-password"><?= t('setup.password') ?></label>
                <input type="password" id="setup-password" name="password" required minlength="8" autocomplete="new-password" aria-describedby="setup-password-hint">
                <small id="setup-password-hint" class="field-hint"><?= t('setup.password_hint') ?></small>

                <label for="setup-password-confirm"><?= t('setup.password_confirm') ?></label>
                <input type="password" id="setup-password-confirm" name="password_confirm" required autocomplete="new-password">

                <button type="submit"><?= t('setup.start') ?></button>
            </form>

            <div class="warning">
                <?= t('setup.removes_itself') ?>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
