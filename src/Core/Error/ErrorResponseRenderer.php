<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Error;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;

/**
 * Enterprise Error Response Renderer.
 *
 * Renders structured 500 responses across different content-negotiation contexts:
 * REST API JSON payloads, HTMX partial alert snippets, and standalone HTML error pages,
 * always emitting defense-in-depth HTTP security headers.
 *
 * @package App\Core\Error
 */
final class ErrorResponseRenderer
{
    private const string CLOSE_DIV = '</div>';
    private const string GENERIC_ERROR_MESSAGE = 'An unexpected internal error occurred.';

    /** @var (callable(string): void)|null Optional header emitter hook for deterministic testing. */
    private static $headerEmitter = null;

    /**
     * Registers an optional header emitter callback (pass `null` to restore native `header()`).
     *
     * @param (callable(string): void)|null $emitter
     */
    public static function setHeaderEmitter(?callable $emitter): void
    {
        self::$headerEmitter = $emitter;
    }

    /**
     * Returns defense-in-depth HTTP security headers emitted on every 500 error response.
     *
     * @return array<string, string>
     */
    public static function securityHeaders(): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options'        => 'DENY',
            'Referrer-Policy'        => 'no-referrer',
            'Cache-Control'          => 'no-store, no-cache, must-revalidate',
        ];
    }

    /**
     * Builds structured markdown error report for one-click clipboard copying.
     */
    public static function buildDebugMarkdown(
        string $errorClass,
        string $message,
        string $file,
        int    $line,
        string $trace
    ): string {
        $sanitizer = new AuditDataSanitizer();
        $method = str_replace(["\r", "\n"], '', (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = $sanitizer->sanitizeUri((string) ($_SERVER['REQUEST_URI'] ?? '/'));

        return sprintf(
            "### 500 Internal Server Error\n" .
            "- **Exception:** `%s`\n" .
            "- **Message:** `%s`\n" .
            "- **Location:** `%s:%d`\n" .
            "- **Request:** `%s %s`\n\n" .
            "```trace\n%s\n```",
            $errorClass,
            $message,
            $file,
            $line,
            $method,
            $uri,
            $trace !== '' ? $trace : 'No trace available'
        );
    }

    /**
     * Safely applies an HTTP status code without triggering PHP 8.6+ E_WARNING promotion
     * when the SAPI has already queued an HTTP status header prior to shutdown.
     */
    public static function emitStatusCode(int $code = 500): void
    {
        if (headers_sent() || http_response_code() === $code) {
            return;
        }
        set_error_handler(static fn(): bool => true);
        try {
            http_response_code($code);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Responds with appropriately formatted 500 error payload based on client request type.
     */
    public static function respondWithError(
        string  $errorClass,
        string  $message,
        string  $file,
        int     $line,
        string  $trace,
        bool    $isDebug,
        ?string $errorId = null
    ): void {
        // @codeCoverageIgnoreStart
        self::emitStatusCode(500);

        if (self::isJsonRequest()) {
            self::renderJsonResponse($errorClass, $message, $file, $line, $trace, $isDebug, $errorId);
            return;
        }

        if (self::isHtmxRequest()) {
            self::renderHtmxSnippet($errorClass, $message, $file, $line, $trace, $isDebug, $errorId);
            return;
        }

        self::renderHtmlPage($errorClass, $message, $file, $line, $trace, $isDebug, $errorId);
        // @codeCoverageIgnoreEnd
    }

    /**
     * Renders JSON error response for API / AJAX callers with UTF-8 substitution and security headers.
     */
    public static function renderJsonResponse(
        string  $errorClass,
        string  $message,
        string  $file,
        int     $line,
        string  $trace,
        bool    $isDebug,
        ?string $errorId = null
    ): void {
        self::emitSecurityHeaders();
        self::emitHeader('Content-Type: application/json; charset=UTF-8');

        $refId = $errorId ?? bin2hex(random_bytes(6));
        $payload = [
            'status'   => 'error',
            'code'     => 500,
            'message'  => $isDebug ? $message : self::GENERIC_ERROR_MESSAGE,
            'error_id' => $refId,
        ];
        if ($isDebug) {
            $payload['exception'] = $errorClass;
            $payload['file']      = $file;
            $payload['line']      = $line;
            $payload['trace']     = $trace !== '' ? explode("\n", $trace) : [];
        }

        $encoded = json_encode(
            $payload,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($encoded === false) {
            $encoded = (string) json_encode([
                'status'   => 'error',
                'code'     => 500,
                'message'  => self::GENERIC_ERROR_MESSAGE,
                'error_id' => $refId,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        echo $encoded;
    }

    /**
     * Renders self-contained HTML alert snippet for HTMX callers.
     */
    public static function renderHtmxSnippet(
        string  $errorClass,
        string  $message,
        string  $file,
        int     $line,
        string  $trace,
        bool    $isDebug,
        ?string $errorId = null
    ): void {
        self::emitSecurityHeaders();
        self::emitHeader('Content-Type: text/html; charset=UTF-8');

        if (!$isDebug) {
            $refId = htmlspecialchars($errorId ?? bin2hex(random_bytes(6)), ENT_QUOTES, 'UTF-8');
            echo '<div class="alert alert-danger p-3 my-2 shadow-sm border border-danger-subtle rounded" ' .
                'role="alert">' .
                '<div class="mb-1"><strong>500 Internal Server Error</strong></div>' .
                '<div>' . self::GENERIC_ERROR_MESSAGE . ' Please contact the system administrator.</div>' .
                '<div class="small text-secondary mt-1 font-monospace">Error ID: ' . $refId . self::CLOSE_DIV .
                self::CLOSE_DIV;
            return;
        }

        $safeClass = htmlspecialchars($errorClass, ENT_QUOTES, 'UTF-8');
        $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $safeFile = htmlspecialchars($file, ENT_QUOTES, 'UTF-8');
        $report = self::buildDebugMarkdown($errorClass, $message, $file, $line, $trace);
        $escapedReport = htmlspecialchars($report, ENT_QUOTES, 'UTF-8');
        $safeTrace = htmlspecialchars($trace, ENT_QUOTES, 'UTF-8');

        echo '<div class="alert alert-danger p-3 my-2 shadow-sm border border-danger-subtle rounded" role="alert">' .
            '<div class="d-flex justify-content-between align-items-center mb-2">' .
            '<span class="badge bg-danger text-white">500 Server Error [DEV]</span>' .
            '<button type="button" class="btn btn-sm btn-outline-danger" data-action="copy-report">' .
            '📋 Copy Error Report' .
            '</button>' .
            '<textarea class="d-none raw-error-report">' . $escapedReport . '</textarea>' .
            self::CLOSE_DIV .
            '<div class="fw-bold font-monospace text-break mb-1">' . $safeClass . ': ' . $safeMsg . self::CLOSE_DIV .
            '<div class="small text-secondary font-monospace text-break mb-2">File: ' .
            $safeFile . ':' . $line . self::CLOSE_DIV .
            '<details class="small">' .
            '<summary class="cursor-pointer text-muted">Show Stack Trace</summary>' .
            '<pre class="bg-dark text-light p-2 rounded mt-1 overflow-auto error-stack-trace-sm">' .
            $safeTrace . '</pre>' .
            '</details>' .
            self::CLOSE_DIV;
    }

    /**
     * Renders full HTML page for standard browser navigation.
     */
    public static function renderHtmlPage(
        string  $errorClass,
        string  $message,
        string  $file,
        int     $line,
        string  $trace,
        bool    $isDebug,
        ?string $errorId = null
    ): void {
        self::emitSecurityHeaders();
        self::emitHeader('Content-Type: text/html; charset=UTF-8');
        if (!$isDebug) {
            self::renderProductionHtmlPage($errorId);
            return;
        }

        $sanitizer = new AuditDataSanitizer();
        $safeClass = htmlspecialchars($errorClass, ENT_QUOTES, 'UTF-8');
        $safeMsg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $safeFile = htmlspecialchars($file, ENT_QUOTES, 'UTF-8');
        $safeTrace = htmlspecialchars($trace, ENT_QUOTES, 'UTF-8');
        $reqMethod = htmlspecialchars((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), ENT_QUOTES, 'UTF-8');
        $safeUri = $sanitizer->sanitizeUri((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        $reqUri = htmlspecialchars($safeUri, ENT_QUOTES, 'UTF-8');
        $report = self::buildDebugMarkdown($errorClass, $message, $file, $line, $trace);
        $escapedReport = htmlspecialchars($report, ENT_QUOTES, 'UTF-8');
        $dashboardHref = self::resolveDashboardHref();

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">' .
            '<meta name="viewport" content="width=device-width, initial-scale=1.0">' .
            '<title>500 Internal Server Error [DEV]</title>' .
            '<link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css">' .
            '<link rel="stylesheet" href="/assets/css/tabler-custom.css"></head>' .
            '<body class="bg-light d-flex flex-column justify-content-center align-items-center min-vh-100 py-4">' .
            '<main class="container container-md"><article class="card shadow-lg border-danger">' .
            '<header class="card-header bg-danger text-white d-flex justify-content-between align-items-center py-3">' .
            '<h3 class="card-title m-0 fw-bold fs-3 text-white">500 Internal Server Error</h3>' .
            '<span class="badge bg-white text-danger fw-bold">DEV / DEBUG MODE</span></header>' .
            '<div class="card-body p-4"><div class="mb-3">' .
            '<span class="badge bg-danger-subtle text-danger fs-6 fw-bold mb-2">' . $safeClass . '</span>' .
            '<div class="alert alert-danger font-monospace text-break fs-5 fw-bold p-3 mb-0 user-select-all">' .
            $safeMsg . '</div></div>' .
            '<div class="card bg-body-tertiary border-0 mb-3 p-3 font-monospace small">' .
            '<div class="mb-1 text-break"><strong class="text-secondary">File:</strong> ' .
            '<span class="text-danger fw-bold user-select-all">' . $safeFile . '</span></div>' .
            '<div class="mb-1"><strong class="text-secondary">Line:</strong> ' .
            '<span class="badge bg-dark text-white">' . $line . '</span></div>' .
            '<div><strong class="text-secondary">Request:</strong> ' .
            '<span class="badge bg-secondary-subtle text-secondary font-monospace">' .
            $reqMethod . ' ' . $reqUri . '</span></div></div>' .
            '<div class="d-flex flex-wrap gap-2 mb-3">' .
            '<button type="button" class="btn btn-danger" id="btn-copy-report" data-action="copy-report">' .
            '📋 Copy Error Report to Clipboard</button>' .
            '<button type="button" class="btn btn-outline-secondary" data-action="reload-page">' .
            'Reload Page</button>' .
            '<a href="' . $dashboardHref . '" class="btn btn-secondary">Return to Dashboard</a></div>' .
            '<textarea id="raw-error-report" class="d-none raw-error-report">' . $escapedReport . '</textarea>' .
            '<details class="border rounded p-3 bg-white">' .
            '<summary class="cursor-pointer text-secondary fw-semibold">' .
            'Show Full Stack Trace</summary>' .
            '<pre class="bg-dark text-light p-3 rounded mt-2 mb-0 ' .
            'overflow-auto font-monospace error-stack-trace-lg">' .
            $safeTrace . '</pre></details></div>' .
            '<footer class="card-footer text-muted small text-center py-2">' .
            'Ammonly Developer Mode &bull; Error details visible in development mode.</footer>' .
            '</article></main>' .
            '<script src="/assets/shared/js/error-page.js" defer></script></body></html>';
    }

    /**
     * Renders safe 500 error page for production environments without leaking internals or traces.
     */
    public static function renderProductionHtmlPage(?string $errorId = null): void
    {
        self::emitSecurityHeaders();
        $refId = htmlspecialchars($errorId ?? bin2hex(random_bytes(6)), ENT_QUOTES, 'UTF-8');
        $dashboardHref = self::resolveDashboardHref();

        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">' .
            '<meta name="viewport" content="width=device-width, initial-scale=1.0">' .
            '<title>500 Internal Server Error</title>' .
            '<link rel="stylesheet" href="/assets/vendor/tabler/tabler.min.css">' .
            '<link rel="stylesheet" href="/assets/css/tabler-custom.css"></head>' .
            '<body class="d-flex flex-column justify-content-center align-items-center vh-100 bg-light p-3">' .
            '<div class="container container-tight"><div class="card p-4 shadow-sm text-center">' .
            '<h3 class="text-danger mb-2">500 Internal Server Error</h3>' .
            '<p class="text-muted mb-3">' .
            self::GENERIC_ERROR_MESSAGE . ' Please contact the system administrator.</p>' .
            '<div class="alert alert-secondary font-monospace small text-center p-2 mb-3">' .
            'Error Reference ID: <strong>' . $refId . '</strong></div>' .
            '<a href="' . $dashboardHref . '" class="btn btn-primary">Return to Dashboard</a></div></div>' .
            '</body></html>';
    }

    /** Resolves the tier-prefixed dashboard URL for error recovery navigation links. */
    public static function resolveDashboardHref(): string
    {
        $tier = (new TierPrefixResolver())->resolveTier();
        $path = $tier->baseUri() . ($tier->hasCapability('cms') ? '/account' : '/dashboard');

        return htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Checks if current request expects a JSON response.
     *
     * Treats `/api/*` (and tier-prefixed `/<tier>/api/*`) paths as JSON regardless of `Accept: *\/*`.
     */
    public static function isJsonRequest(): bool
    {
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $path = explode('?', $requestUri, 2)[0];
        if (
            $path === '/api'
            || str_starts_with($path, '/api/')
            || preg_match('#^/(?:' . implode('|', TierRegistry::names()) . ')/api(?:/|$)#', $path) === 1
        ) {
            return true;
        }

        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        if (str_contains($accept, 'application/json')) {
            return true;
        }

        $xhr = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));

        return $xhr === 'xmlhttprequest' && !isset($_SERVER['HTTP_HX_REQUEST']);
    }

    /** Checks if current request is originated by HTMX. */
    public static function isHtmxRequest(): bool
    {
        return isset($_SERVER['HTTP_HX_REQUEST']);
    }

    private static function emitSecurityHeaders(): void
    {
        foreach (self::securityHeaders() as $name => $value) {
            self::emitHeader("{$name}: {$value}");
        }
    }

    private static function emitHeader(string $headerLine): void
    {
        if (self::$headerEmitter !== null) {
            (self::$headerEmitter)($headerLine);
            return;
        }
        if (!headers_sent()) {
            header($headerLine);
        }
    }
}
