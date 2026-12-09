<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Logs\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Audit\Domain\Model\SecurityEventSeverity;
use App\Core\Audit\Domain\Model\SecurityEventType;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Error\CentralErrorHandler;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\LoggedUrlRedactor;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Logs\Application\DTO\JsErrorLogRequestDto;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * JavaScript and CSP Error Logging REST API Controller.
 *
 * Receives client-side browser errors and CSP violation reports,
 * writing structured logs to storage/logs/ for debugging and telemetry.
 *
 * @package App\Modules\Logs\Presentation\Api
 */
final readonly class JsErrorLogApiController
{
    private const int MAX_LOG_FILE_SIZE = 5242880; // 5MB
    private const string ENTRY_DELIMITER = '--------------------------------------------------';
    private const string LOG_FILE_JS = 'js_errors.log';
    private const string LOG_FILE_CLIENT = 'client_errors.log';
    private const string LOG_FILE_CSP = 'csp_violations.log';
    private const string LOOPBACK_IP = '127.0.0.1';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private string $logDirectory,
        private ?SecurityAuditLogger $securityLogger = null,
        private ?TierStoragePathResolverInterface $pathResolver = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?AppTier $activeTier = null,
        private ?SessionInterface $session = null,
    ) {
    }

    /** Handles browser JS error submission. */
    public function log(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->extractPayload($request);
        $dto = new JsErrorLogRequestDto(
            message:   (string) ($body['message'] ?? 'Unknown JavaScript Error'),
            url:       (string) ($body['url'] ?? 'Unknown URL'),
            line:      (int) ($body['line'] ?? 0),
            column:    (int) ($body['column'] ?? 0),
            stack:     (string) ($body['stack'] ?? ''),
            userAgent: is_string($body['userAgent'] ?? null) ? $body['userAgent'] : '',
        );
        $val = (new RequestValidationService())->validateDto($dto);
        if (!$val->isValid) {
            return $this->createJsonResponse(422, [
                'success' => false, 'status' => false, 'error' => $val->getFirstError() ?? 'Invalid payload.',
                'data' => null,
            ]);
        }

        $message = $this->sanitizeSingleLineField($dto->message, 1000, 'Unknown JavaScript Error');
        $url = $this->sanitizeLoggedUrl($dto->url, 'Unknown URL');
        $stack = $this->sanitizeStackField($dto->stack, 5000);
        [$userAgent, $ipAddress] = $this->resolveClientMeta($request, ['userAgent' => $dto->userAgent]);

        $entry = sprintf(
            "[%s] [JS_ERROR] [IP: %s] [UA: %s]\nMessage: %s\nURL: %s (Line: %d, Col: %d)\nStack:\n%s\n%s\n",
            date('Y-m-d H:i:s'), $ipAddress, $userAgent, $message, $url, $dto->line, $dto->column,
            $stack !== '' ? $stack : 'None', self::ENTRY_DELIMITER
        );
        $this->appendLog(self::LOG_FILE_JS, $entry);

        return $this->createJsonResponse(201, [
            'success' => true, 'status' => true, 'message' => 'JS error logged successfully', 'data' => null,
        ]);
    }

    /** Handles CSP violation reports sent by browsers. */
    public function logCsp(ServerRequestInterface $request): ResponseInterface
    {
        $payload = $this->extractPayload($request);
        $rawReport = $payload['csp-report'] ?? $payload;
        /** @var array<string, mixed> $report */
        $report = is_array($rawReport) ? $rawReport : [];

        $documentUri = $this->sanitizeLoggedUrl((string) ($report['document-uri'] ?? $report['documentURI'] ?? ''));
        $blockedUri = $this->sanitizeLoggedUrl((string) ($report['blocked-uri'] ?? $report['blockedURI'] ?? ''));
        $violatedDirective = $this->sanitizeSingleLineField(
            (string) ($report['violated-directive'] ?? $report['violatedDirective'] ?? 'Unknown'), 200, 'Unknown'
        );
        $effectiveDirective = $this->sanitizeSingleLineField(
            (string) ($report['effective-directive'] ?? $report['effectiveDirective'] ?? ''), 200
        );
        $originalPolicy = $this->sanitizeSingleLineField(
            (string) ($report['original-policy'] ?? $report['originalPolicy'] ?? ''), 1000
        );
        [$userAgent, $ipAddress] = $this->resolveClientMeta($request, $report);

        $entry = sprintf(
            "[%s] [CSP_VIOLATION] [IP: %s] [UA: %s]\nDocument URI: %s\nBlocked URI: %s\n"
            . "Violated Directive: %s (Effective: %s)\nOriginal Policy: %s\n%s\n",
            date('Y-m-d H:i:s'), $ipAddress, $userAgent, $documentUri, $blockedUri, $violatedDirective,
            $effectiveDirective !== '' ? $effectiveDirective : 'N/A',
            $originalPolicy !== '' ? $originalPolicy : 'N/A', self::ENTRY_DELIMITER
        );
        $this->appendLog(self::LOG_FILE_CSP, $entry);

        $this->securityLogger?->log(
            SecurityEventType::CSP_VIOLATION,
            SecurityEventSeverity::HIGH,
            "CSP violation on {$documentUri}: blocked '{$blockedUri}', directive '{$violatedDirective}'",
            [
                'document_uri' => $documentUri, 'blocked_uri' => $blockedUri,
                'violated_directive' => $violatedDirective, 'effective_directive' => $effectiveDirective,
            ],
            $request
        );

        return $this->createJsonResponse(201, [
            'success' => true, 'status' => true, 'message' => 'CSP violation logged successfully', 'data' => null,
        ]);
    }

    /** Returns recent client logs for Panel administrators. */
    public function list(ServerRequestInterface $request): ResponseInterface
    {
        if (($denied = $this->authorizeAdminLogs($request, false)) !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $type = (string) ($params['type'] ?? 'all');
        $files = match ($type) {
            'csp'   => [self::LOG_FILE_CSP],
            'js'    => [self::LOG_FILE_JS],
            default => [self::LOG_FILE_JS, self::LOG_FILE_CSP, self::LOG_FILE_CLIENT],
        };
        $targetDir = $this->resolveEffectiveLogDirectory();
        $chunks = [];
        foreach ($files as $fileName) {
            $logPath = SafeStoragePathResolver::resolve($targetDir, $fileName);
            if ($logPath !== null && is_file($logPath) && is_readable($logPath)) {
                $raw = file_get_contents($logPath);
                if (is_string($raw)) {
                    $chunks[] = $raw;
                }
            }
        }
        $content = implode('', $chunks);

        return $this->createJsonResponse(200, [
            'success' => true, 'status' => true, 'type' => $type,
            'content' => $content, 'data' => ['type' => $type, 'content' => $content],
        ]);
    }

    /** Clears client logs for authorized Panel administrators. */
    public function clear(?ServerRequestInterface $request = null): ResponseInterface
    {
        if (($denied = $this->authorizeAdminLogs($request, true)) !== null) {
            return $denied;
        }

        $dirs = array_unique([$this->logDirectory, $this->resolveEffectiveLogDirectory()]);
        foreach ($dirs as $dir) {
            foreach ([self::LOG_FILE_JS, self::LOG_FILE_CSP, self::LOG_FILE_CLIENT] as $file) {
                $filePath = SafeStoragePathResolver::resolveWritable($dir, $file);
                if ($filePath !== null && is_file($filePath) && is_writable($filePath)) {
                    unlink($filePath);
                }
            }
        }
        return $this->createJsonResponse(200, [
            'success' => true, 'status' => true, 'message' => 'Client logs cleared successfully', 'data' => null,
        ]);
    }

    private function authorizeAdminLogs(?ServerRequestInterface $request, bool $isClear): ?ResponseInterface
    {
        $ctx = $this->resolvePermissionContext($request);
        $allowed = $this->resolveRequestTier($request)->isPanel()
            && $ctx !== null && $ctx->isAuthenticated()
            && $ctx->actorTierId === AppTier::panel()->tierId()
            && $this->hasLogCapability($ctx, $isClear);
        return $allowed ? null : $this->createJsonResponse(403, [
            'success' => false, 'status' => false, 'error' => 'Forbidden: Insufficient permissions.', 'data' => null,
        ]);
    }

    private function hasLogCapability(PermissionContext $ctx, bool $isClear): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        $guard = $this->permissionGuard;
        $canView = $guard->canView($ctx, 'logs')
            || $guard->canView($ctx, 'system_debugging')
            || $guard->canTool($ctx, 'system_debugging');
        return $canView && (!$isClear
            || $guard->canAction($ctx, 'clear', 'logs')
            || $guard->canAction($ctx, 'delete', 'logs')
            || $guard->canAction($ctx, 'clear_logs', 'system_debugging'));
    }

    private function resolvePermissionContext(?ServerRequestInterface $request): ?PermissionContext
    {
        $rawCtx = $request?->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE)
            ?? $request?->getAttribute('permission_context');
        if ($rawCtx instanceof PermissionContext) {
            return $rawCtx;
        }

        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($session === null) {
            return null;
        }
        if ($request !== null) {
            $resolved = (new PermissionContextFactory($session))->createFromRequest($request);
        } else {
            $user = $session->get('user');
            $resolved = is_array($user) && !empty($user['id'])
                ? PermissionContext::fromSession($user, self::LOOPBACK_IP)
                : null;
        }

        return $resolved;
    }

    private function resolveRequestTier(?ServerRequestInterface $request): AppTier
    {
        $attr = $request?->getAttribute('tier') ?? $request?->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        if (is_string($attr) && $attr !== '') {
            $parsed = AppTier::tryFromProfile($attr);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return $this->activeTier ?? (new TierPrefixResolver())->resolveTier($request?->getUri()->getPath() ?? '');
    }

    /**
     * @param array<string, mixed> $source
     * @return array{0: string, 1: string}
     */
    private function resolveClientMeta(ServerRequestInterface $request, array $source): array
    {
        $fallbackUa = $request->getHeaderLine('User-Agent') ?: 'Browser';
        $rawUa = isset($source['userAgent']) && is_string($source['userAgent']) && $source['userAgent'] !== ''
            ? $source['userAgent']
            : $fallbackUa;
        $userAgent = str_replace(['[', ']'], ['(', ')'], $this->sanitizeSingleLineField($rawUa, 500, 'Browser'));
        $ipAddress = $this->sanitizeSingleLineField(
            ClientIpResolver::fromEnvironment()->resolve($request),
            64,
            self::LOOPBACK_IP
        );

        return [$userAgent, $ipAddress];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractPayload(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();

        /** @var array<string, mixed> */
        return is_array($parsed) ? $parsed : [];
    }

    /** Sanitizes single-line user-supplied log metadata, stripping control chars and entry delimiters. */
    private function sanitizeSingleLineField(string $value, int $maxLength, string $fallback = ''): string
    {
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        $clean = str_ireplace('===ENTRY===', '[ENTRY]', $clean);
        $clean = (string) preg_replace('/-{5,}/', '----', $clean);
        $trimmed = trim($clean);

        return mb_substr($trimmed !== '' ? $trimmed : $fallback, 0, $maxLength);
    }

    /** Drops query string and fragment (one-time tokens from e-mail links) before a URL is logged. */
    private function sanitizeLoggedUrl(string $url, string $fallback = 'Unknown'): string
    {
        return $this->sanitizeSingleLineField(LoggedUrlRedactor::stripQueryAndFragment($url), 500, $fallback);
    }

    /** Sanitizes multi-line stack traces, stripping control chars, entry delimiters, and forged headers. */
    private function sanitizeStackField(string $value, int $maxLength): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $value);
        $clean = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/', '', $normalized);
        $clean = str_ireplace('===ENTRY===', '[ENTRY]', $clean);
        $clean = (string) preg_replace('/-{5,}/', '----', $clean);
        $clean = (string) preg_replace('/^(Message|File|URL|Trace|Stack):/mi', '  $1:', $clean);

        return mb_substr(trim($clean), 0, $maxLength);
    }

    /** Appends an entry to the resolved tier log directory without redundant duplicate writes. */
    private function appendLog(string $fileName, string $entry): void
    {
        $this->writeRotatedFile($this->resolveEffectiveLogDirectory(), $fileName, $entry);
    }

    private function resolveEffectiveLogDirectory(): string
    {
        $logDir = rtrim($this->logDirectory, '/\\');

        return $this->resolveTierLogDirectory($logDir) ?? $logDir;
    }

    private function writeRotatedFile(string $dir, string $fileName, string $entry): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $logFile = SafeStoragePathResolver::resolveWritable($dir, $fileName);
        if ($logFile === null) {
            return;
        }
        if (is_file($logFile) && (int) filesize($logFile) > self::MAX_LOG_FILE_SIZE) {
            $rotated = SafeStoragePathResolver::resolveWritable($dir, $fileName . '.1');
            if ($rotated !== null) {
                rename($logFile, $rotated);
            }
        }

        if (is_dir(dirname($logFile)) && is_writable(dirname($logFile))) {
            file_put_contents($logFile, $entry, FILE_APPEND | LOCK_EX);
        }
    }

    private function resolveTierLogDirectory(string $logDir): ?string
    {
        $normalized = rtrim(str_replace('\\', '/', $logDir), '/');
        if (basename($normalized) !== 'logs' && $this->pathResolver === null) {
            return null;
        }
        $sharedResolver = $this->pathResolver ?? CentralErrorHandler::getPathResolver();

        try {
            $resolver = $sharedResolver ?? new TierStoragePathResolver();
            if (str_ends_with($normalized, '/storage/logs')) {
                $resolvedPath = $resolver->getLogsPath(substr($normalized, 0, -strlen('/storage/logs')));
            } else {
                $resolvedPath = $sharedResolver !== null
                    ? $resolver->getLogsPath($normalized)
                    : $normalized . '/' . $resolver->resolveTier()->value;
            }

            return $resolvedPath;
        } catch (Exception $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    /** @param array<string, mixed> $data */
    private function createJsonResponse(int $status, array $data): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->getBody()->write($json);

        return $response->withHeader('Content-Type', 'application/json');
    }
}
