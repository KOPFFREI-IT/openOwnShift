<?php
/**
 * The answer of a controller action. Actions return it instead of printing
 * and ending the request; the router sends it. Tests read status and body
 * directly.
 */
final class ApiResponse {
    // Defense in depth against XSS if a response is ever embedded in HTML
    public const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

    /**
     * @param mixed $body JSON body (null for file and already sent responses)
     * @param array<string, string> $headers
     */
    private function __construct(
        public readonly int $status,
        public readonly mixed $body,
        private readonly array $headers = [],
        private readonly ?\Closure $output = null,
        private readonly bool $alreadySent = false,
    ) {}

    public static function json(mixed $body, int $status = 200): self {
        return new self($status, $body);
    }

    /** Default error code per HTTP status (docs/api.md) */
    private const ERROR_CODES = [
        400 => 'invalid_input', 401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found',
        409 => 'conflict', 413 => 'too_large', 422 => 'invalid_input', 429 => 'too_many_requests',
        500 => 'internal_error', 503 => 'unavailable',
    ];

    /** Success: { "data": ... } */
    public static function data(mixed $data = null, int $status = 200): self {
        return new self($status, ['data' => $data]);
    }

    /**
     * Error: { "error": { "code", "message", ...extra } }
     *
     * @param array<string, mixed> $extra
     */
    public static function error(string $message, int $status = 400, ?string $code = null, array $extra = []): self {
        $code ??= self::ERROR_CODES[$status] ?? ($status >= 500 ? 'internal_error' : 'invalid_input');
        return new self($status, ['error' => ['code' => $code, 'message' => $message] + $extra]);
    }

    /**
     * Text or binary content such as CSV, ICS or HTML.
     *
     * @param array<string, string> $headers
     */
    public static function content(string $content, array $headers = [], int $status = 200): self {
        return new self($status, null, $headers, static function () use ($content): void {
            echo $content;
        });
    }

    /**
     * Streams a file (large backups and archives stay out of memory).
     *
     * @param array<string, string> $headers
     */
    public static function file(string $path, array $headers = []): self {
        $headers['Content-Length'] = (string)filesize($path);
        return new self(200, null, $headers, static function () use ($path): void {
            readfile($path);
        });
    }

    /** The response went out early (see BaseController::respondEarly) */
    public static function alreadySent(): self {
        return new self(200, null, [], null, true);
    }

    /**
     * Identifies the deployed version without naming it (the exact version is
     * only shown to signed-in users): open pages compare it and reload after
     * an update instead of running old code against the new API.
     */
    public static function build(): string {
        $file = __DIR__ . '/../config/version.php';
        $version = defined('APP_VERSION') ? APP_VERSION : '';
        return substr(hash('sha256', $version . '|' . (string)@filemtime($file) . '|' . __DIR__), 0, 12);
    }

    public function send(): void {
        if ($this->alreadySent) {
            return;
        }
        http_response_code($this->status);
        header('X-App-Build: ' . self::build());
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->output) {
            // Stray output before a file (e.g. a notice) would corrupt it
            while (ob_get_level()) {
                ob_end_clean();
            }
            ($this->output)();
            return;
        }
        echo json_encode($this->body, self::JSON_FLAGS);
    }
}
