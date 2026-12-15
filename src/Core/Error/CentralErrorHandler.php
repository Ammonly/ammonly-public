<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Error;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\AuditDataSanitizer;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Updater\Service\HotfixRuntimeHealthTracker;
use DateTimeImmutable;
use Throwable;

/**
 * Central Error and Exception Handler Engine.
 *
 * Captures PHP errors, uncaught exceptions, and fatal shutdown errors, sanitizing
 * URIs, messages, stack traces, and request correlation IDs before writing logs.
 *
 * @package App\Core\Error
 */
final class CentralErrorHandler
{
    private const string STORAGE_LOGS_SUFFIX = '/storage/logs';
    private const string REQUEST_ID_PATTERN = '/^[a-zA-Z0-9._:-]{1,64}$/';
    private const string LOG_FILENAME = '/php_errors.log';

    private static ?string $logDirectory = null;
    private static ?bool $debug = null;

    /** @var (callable(): bool)|null */
    private static $tierDebugResolver = null;

    private static ?TierStoragePathResolverInterface $pathResolver = null;
    private static ?ClientIpResolver $ipResolver = null;
    private static bool $registered = false;
    private static bool $inErrorRendering = false;

    /** Registers global PHP error, exception, and shutdown handlers. */
    public static function register(string $logDirectory): void
    {
        if (self::$registered) {
            self::unregister();
        }
        self::$logDirectory = $logDirectory;
        self::ensureLogDirectoryExists($logDirectory);

        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        register_shutdown_function([self::class, 'handleShutdown']);
        self::$registered = true;
    }

    /** @param (callable(): bool)|null $resolver */
    public static function setTierDebugResolver(?callable $resolver): void
    {
        self::$tierDebugResolver = $resolver;
    }

    /** Registers tier storage path resolver so runtime errors write to the active tier log directory. */
    public static function setPathResolver(?TierStoragePathResolverInterface $resolver): void
    {
        self::$pathResolver = $resolver;
    }

    public static function getPathResolver(): ?TierStoragePathResolverInterface
    {
        return self::$pathResolver;
    }

    /** Registers custom trusted-proxy ClientIpResolver (mainly for DI and deterministic tests). */
    public static function setIpResolver(?ClientIpResolver $resolver): void
    {
        self::$ipResolver = $resolver;
    }

    /** Unregisters error and exception handlers and resets per-request callbacks. */
    public static function unregister(): void
    {
        if (!self::$registered) {
            return;
        }

        restore_error_handler();
        restore_exception_handler();
        self::$registered = false;
        self::$inErrorRendering = false;
        self::$tierDebugResolver = null;
        self::$pathResolver = null;
        self::$ipResolver = null;
    }

    /** Configures explicit debug mode override. */
    public static function setDebug(?bool $debug): void
    {
        self::$debug = $debug;
    }

    /** Determines whether application is currently running in debug/developer mode. */
    public static function isDebugMode(): bool
    {
        if (self::$debug !== null) {
            return self::$debug;
        }
        if (self::isTierDebugEnabled()) {
            return true;
        }

        return self::resolveDebugFlag() ?? self::resolveEnvIsDev();
    }

    private static function isTierDebugEnabled(): bool
    {
        if (self::$tierDebugResolver === null) {
            return false;
        }
        try {
            return (bool) (self::$tierDebugResolver)();
        } catch (Throwable $e) {
            error_log($e->getMessage());

            return false;
        }
    }

    private static function resolveDebugFlag(): ?bool
    {
        $candidates = [
            $_ENV['APP_DEBUG'] ?? null,
            $_SERVER['APP_DEBUG'] ?? null,
            getenv('APP_DEBUG') ?: null,
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate !== false && $candidate !== '') {
                return (bool) filter_var($candidate, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return null;
    }

    private static function resolveEnvIsDev(): bool
    {
        $candidates = [
            $_ENV['APP_ENV'] ?? null,
            $_SERVER['APP_ENV'] ?? null,
            getenv('APP_ENV') ?: null,
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate !== false && $candidate !== '') {
                return in_array(strtolower(trim((string) $candidate)), ['dev', 'development', 'local'], true);
            }
        }

        return false;
    }

    /**
     * Converts non-suppressed PHP runtime errors into ConvertedPhpErrorException.
     *
     * @throws ConvertedPhpErrorException
     */
    public static function handleError(int $severity, string $message, string $file, int $line): bool
    {
        if (self::$inErrorRendering || !(error_reporting() & $severity)) {
            return false;
        }

        throw new ConvertedPhpErrorException($message, 0, $severity, $file, $line);
    }

    /** Handles uncaught exceptions. */
    public static function handleException(Throwable $exception): void
    {
        $errorId = bin2hex(random_bytes(6));
        $trace = $exception->getTraceAsString();
        self::writeLog(
            'PHP_EXCEPTION',
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            $trace,
            $errorId
        );
        // @codeCoverageIgnoreStart
        self::renderWebErrorSafely(
            get_class($exception),
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            $trace,
            $errorId
        );
        // @codeCoverageIgnoreEnd
    }

    /** Handles fatal shutdown errors. */
    public static function handleShutdown(): void
    {
        // @codeCoverageIgnoreStart
        $error = error_get_last();
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if ($error !== null && in_array($error['type'], $fatalTypes, true)) {
            $errorId = bin2hex(random_bytes(6));
            self::writeLog('PHP_FATAL_ERROR', $error['message'], $error['file'], $error['line'], '', $errorId);
            self::renderWebErrorSafely(
                'PHP Fatal Error',
                $error['message'],
                $error['file'],
                $error['line'],
                '',
                $errorId
            );
        }
        // @codeCoverageIgnoreEnd
    }

    /** @codeCoverageIgnore */
    private static function renderWebErrorSafely(
        string $class, string $msg, string $file, int $line, string $trace, string $errorId
    ): void {
        if (PHP_SAPI === 'cli' || headers_sent() || self::$inErrorRendering) {
            return;
        }
        self::$inErrorRendering = true;
        try {
            ErrorResponseRenderer::respondWithError($class, $msg, $file, $line, $trace, self::isDebugMode(), $errorId);
        } catch (Throwable $renderError) {
            error_log('[Ammonly CentralErrorHandler RenderFallback] ' . $renderError->getMessage());
        } finally {
            self::$inErrorRendering = false;
        }
    }

    /** Builds structured markdown error report for one-click clipboard copying. */
    public static function buildDebugMarkdown(
        string $errorClass,
        string $message,
        string $file,
        int    $line,
        string $trace
    ): string {
        return ErrorResponseRenderer::buildDebugMarkdown($errorClass, $message, $file, $line, $trace);
    }

    /**
     * Writes a sanitized, microsecond-timestamped log entry to storage logs with system error_log fallback.
     */
    public static function writeLog(
        string $type,
        string $message,
        string $file,
        int $line,
        string $trace,
        ?string $errorId = null
    ): void {
        $dir = self::$logDirectory ?? dirname(__DIR__, 3) . self::STORAGE_LOGS_SUFFIX;
        self::ensureLogDirectoryExists($dir);
        HotfixRuntimeHealthTracker::notifyCrashFile($file);

        $entry = self::formatLogEntry($type, $message, $file, $line, $trace, $errorId);
        $written = self::appendLogFile($dir . self::LOG_FILENAME, $entry);

        $tierDir = self::resolveTierLogDirectory($dir);
        if ($tierDir !== null && $tierDir !== rtrim(str_replace('\\', '/', $dir), '/')) {
            self::ensureLogDirectoryExists($tierDir);
            self::appendLogFile($tierDir . self::LOG_FILENAME, $entry);
        }

        if (!$written) {
            // @codeCoverageIgnoreStart
            error_log('[Ammonly CentralErrorHandler Fallback] ' . $entry);
            // @codeCoverageIgnoreEnd
        }
    }

    private static function formatLogEntry(
        string $type,
        string $message,
        string $file,
        int $line,
        string $trace,
        ?string $errorId
    ): string {
        $sanitizer = new AuditDataSanitizer();
        $ipResolver = self::$ipResolver ?? ClientIpResolver::fromEnvironment();

        $timestamp = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $requestUri = $sanitizer->sanitizeUri((string) ($_SERVER['REQUEST_URI'] ?? 'CLI'));
        $requestMethod = str_replace(["\r", "\n"], '', (string) ($_SERVER['REQUEST_METHOD'] ?? 'CLI'));
        $ipAddress = $ipResolver->resolveServerParams($_SERVER);
        $userAgent = str_replace(["\r", "\n"], '', (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'N/A'));
        $rawSessionId = (string) session_id();
        $sessionId = $rawSessionId !== '' ? substr(hash('sha256', $rawSessionId), 0, 12) : 'none';
        $reqIdSegment = self::formatRequestIdSegment();
        $idSegment = $errorId !== null && $errorId !== '' ? ' [Error-ID: ' . $errorId . ']' : '';
        $safeMessage = $sanitizer->sanitizeText($message);
        $traceBody = $trace !== '' ? $sanitizer->sanitizeText($trace) : 'None';

        return sprintf(
            "[%s] [%s] [%s %s] [IP: %s] [User: guest] [Session: %s] [UA: %s]%s%s\n"
            . "Message: %s\nFile: %s:%d\nTrace:\n%s\n--------------------------------------------------\n",
            $timestamp,
            $type,
            $requestMethod,
            $requestUri,
            $ipAddress,
            $sessionId,
            $userAgent,
            $reqIdSegment,
            $idSegment,
            $safeMessage,
            $file,
            $line,
            $traceBody
        );
    }

    private static function formatRequestIdSegment(): string
    {
        $raw = $_SERVER['AMMONLY_REQUEST_ID'] ?? $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        if (!is_string($raw)) {
            return '';
        }
        $trimmed = trim($raw);

        return preg_match(self::REQUEST_ID_PATTERN, $trimmed) === 1
            ? ' [Request-ID: ' . $trimmed . ']'
            : '';
    }

    private static function resolveTierLogDirectory(string $dir): ?string
    {
        $normalizedDir = rtrim(str_replace('\\', '/', $dir), '/');
        if (self::$logDirectory !== null && basename($normalizedDir) !== 'logs' && self::$pathResolver === null) {
            return null;
        }

        try {
            $resolver = self::$pathResolver ?? new TierStoragePathResolver();

            return self::computeTierLogsPath($normalizedDir, $resolver);
        } catch (Throwable $e) {
            error_log('[Ammonly CentralErrorHandler TierPath] ' . $e->getMessage());

            return null;
        }
    }

    private static function computeTierLogsPath(
        string $normalizedDir,
        TierStoragePathResolverInterface $resolver
    ): string {
        if (str_ends_with($normalizedDir, self::STORAGE_LOGS_SUFFIX)) {
            return $resolver->getLogsPath(substr($normalizedDir, 0, -strlen(self::STORAGE_LOGS_SUFFIX)));
        }

        return self::$pathResolver !== null
            ? $resolver->getLogsPath($normalizedDir)
            : $normalizedDir . '/' . $resolver->resolveTier()->value;
    }

    private static function appendLogFile(string $path, string $entry): bool
    {
        set_error_handler(static fn(): bool => true);
        try {
            return file_put_contents($path, $entry, FILE_APPEND | LOCK_EX) !== false;
        } finally {
            restore_error_handler();
        }
    }

    private static function ensureLogDirectoryExists(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        set_error_handler(static fn(): bool => true);
        try {
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        } finally {
            restore_error_handler();
        }
    }
}
