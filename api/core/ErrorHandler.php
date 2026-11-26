<?php
/**
 * Uniform error handling.
 *
 * Unhandled errors go with an error ID and stack trace to logs/api-errors.log,
 * the browser only gets the error ID. All other PHP messages (error_log) go to
 * logs/php-errors.log instead of a file in the web directory. Stack traces
 * contain no arguments (zend.exception_ignore_args), so no passwords appear.
 */

// Messages come from the language files (t()); the handler must also run on its own
require_once __DIR__ . '/../helpers/functions.php';
require_once __DIR__ . '/ApiResponse.php';

class ErrorHandler {
    private static $logFile;

    /** Messages that are only logged: they appear e.g. after a PHP update at the host and break nothing */
    private const LOG_ONLY = E_DEPRECATED | E_USER_DEPRECATED | E_NOTICE | E_USER_NOTICE;

    public static function init($logFile = null) {
        self::$logFile = $logFile ?: __DIR__ . '/../../logs/api-errors.log';

        $logDir = dirname(self::$logFile);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
        ini_set('zend.exception_ignore_args', '1');
        $phpLog = $logDir . '/php-errors.log';
        self::rotateIfNeeded($phpLog);
        ini_set('log_errors', '1');
        ini_set('error_log', $phpLog);

        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function handleError($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        if ($severity & self::LOG_ONLY) {
            error_log(sprintf('Notice: %s in %s:%d', $message, $file, $line));
            return true;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    public static function handleException(Throwable $exception) {
        $errorId = uniqid('ERR_');

        self::logError($errorId, $exception);

        // A response already sent (e.g. respondEarly) cannot be changed any
        // more; the error is in the log
        if (headers_sent()) {
            exit;
        }

        http_response_code(500);
        // Details only when a development environment is set explicitly;
        // display_errors is on by default at some web hosts
        $isDevelopment = getenv('APP_ENV') === 'development';

        $error = [
            'code' => 'internal_error',
            'message' => t('common.internal_error'),
            'error_id' => $errorId,
        ];
        if ($isDevelopment) {
            $error += [
                'exception' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => $exception->getTraceAsString(),
            ];
        }

        echo json_encode(['error' => $error], ApiResponse::JSON_FLAGS);
        exit;
    }

    public static function handleShutdown() {
        $error = error_get_last();
        if ($error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE])) {
            self::handleException(new ErrorException(
                $error['message'], 0, $error['type'], $error['file'], $error['line']
            ));
        }
    }

    private static function logError($errorId, $exception) {
        $logEntry = sprintf(
            "[%s] %s: %s in %s:%d\nStack trace:\n%s\n\n",
            date('Y-m-d H:i:s'),
            $errorId,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            $exception->getTraceAsString()
        );
        
        // If logs/ is not writable or the disk is full, logging must not prevent
        // the error response: then use PHP's default log
        $written = false;
        if (self::$logFile) {
            try {
                self::rotateIfNeeded(self::$logFile);
                $written = @error_log($logEntry, 3, self::$logFile);
            } catch (Throwable $e) {
                $written = false;
            }
        }
        if (!$written) {
            @error_log($logEntry);
        }
    }

    /**
     * Size-based log rotation: above $maxBytes the log file is rotated to
     * api-errors.1.log (at most $keep generations, the oldest is dropped).
     * Without rotation the log would grow without limit on shared hosting
     * with a quota.
     *
     * Rotated files keep the .log extension, so the .htaccess FilesMatch
     * protection ("\.log$") still covers them.
     */
    private static function rotateIfNeeded($logFile, $maxBytes = 5242880, $keep = 3) {
        if (!is_file($logFile)) {
            return;
        }
        clearstatcache(true, $logFile);
        if (filesize($logFile) < $maxBytes) {
            return;
        }

        // Remove the oldest generation, then shift 1..(keep-1) up
        $oldest = self::rotatedName($logFile, $keep);
        if (is_file($oldest)) {
            @unlink($oldest);
        }
        for ($i = $keep - 1; $i >= 1; $i--) {
            $src = self::rotatedName($logFile, $i);
            if (is_file($src)) {
                @rename($src, self::rotatedName($logFile, $i + 1));
            }
        }
        @rename($logFile, self::rotatedName($logFile, 1));
    }

    /**
     * Name of a rotated log file: api-errors.log -> api-errors.N.log
     */

    private static function rotatedName($logFile, $n) {
        if (substr($logFile, -4) === '.log') {
            return substr($logFile, 0, -4) . '.' . $n . '.log';
        }
        return $logFile . '.' . $n;
    }
}

