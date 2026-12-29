<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Diagnostics;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierDebugConfigurationServiceInterface;
use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Opt-in PSR-15 middleware emitting W3C Server-Timing headers exclusively for authorized diagnostic requests.
 *
 * Security Invariant: Unauthenticated production traffic receives zero Server-Timing headers and incurs
 * zero database lookups.
 */
final readonly class ServerTimingMiddleware implements MiddlewareInterface
{
    public const string HEADER_PERF_TOKEN = 'X-Ammonly-Perf-Token';
    public const string HEADER_DEBUG_TIMING = 'X-Ammonly-Debug-Timing';
    public const string HEADER_SERVER_TIMING = 'Server-Timing';
    public const string ENV_PERF_TOKEN = 'AMMONLY_PERF_DIAGNOSTIC_TOKEN';
    private const int MIN_DIAGNOSTIC_TOKEN_LENGTH = 16;

    /**
     * @param PDO|null                                    $pdo              Optional PDO connection for SQL timing.
     * @param TierDebugConfigurationServiceInterface|null $tierDebugService Optional per-tier debug config service.
     * @param AppTier|null                                $activeTier       Active tier for debug gate evaluation.
     * @param float                                       $bootstrapMs      Container bootstrap duration in ms.
     */
    public function __construct(
        private ?PDO $pdo = null,
        private ?TierDebugConfigurationServiceInterface $tierDebugService = null,
        private ?AppTier $activeTier = null,
        private float $bootstrapMs = 0.0,
    ) {
    }

    /**
     * Processes the HTTP request and appends W3C Server-Timing metrics only when authorized.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->isDiagnosticsAuthorized($request)) {
            return $handler->handle($request);
        }

        $collector = new RequestTimingCollector();
        $collector->recordBootstrapMs($this->bootstrapMs);
        RequestTimingCollector::activate($collector);
        $this->attachPdoStatementProfiler();

        $startedNs = hrtime(true);
        try {
            $response = $handler->handle($request);
        } finally {
            $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000.0;
            $collector->recordTotalMs($elapsedMs);
            RequestTimingCollector::deactivate();
        }

        return $response->withHeader(self::HEADER_SERVER_TIMING, $collector->formatServerTimingHeader());
    }

    /**
     * Evaluates whether the current environment or request is authorized to receive Server-Timing telemetry.
     */
    public function isDiagnosticsAuthorized(ServerRequestInterface $request): bool
    {
        return $this->isDevelopmentOrTestEnvironment()
            || $this->hasValidDiagnosticToken($request)
            || $this->isTierDebugTimingAuthorized($request);
    }

    private function isDevelopmentOrTestEnvironment(): bool
    {
        $rawEnv = $_ENV['APP_ENV'] ?? getenv('APP_ENV');
        $appEnv = strtolower(trim(is_string($rawEnv) ? $rawEnv : 'prod'));
        $rawDebug = $_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG');
        $appDebug = filter_var($rawDebug !== false ? $rawDebug : false, FILTER_VALIDATE_BOOLEAN);

        return $appEnv === 'dev' || $appEnv === 'test' || $appDebug;
    }

    private function hasValidDiagnosticToken(ServerRequestInterface $request): bool
    {
        $rawConfigured = $_ENV[self::ENV_PERF_TOKEN] ?? getenv(self::ENV_PERF_TOKEN);
        $expectedToken = trim(is_string($rawConfigured) ? $rawConfigured : '');
        $providedToken = trim($request->getHeaderLine(self::HEADER_PERF_TOKEN));
        if (strlen($expectedToken) < self::MIN_DIAGNOSTIC_TOKEN_LENGTH || $providedToken === '') {
            return false;
        }

        return hash_equals($expectedToken, $providedToken);
    }

    private function isTierDebugTimingAuthorized(ServerRequestInterface $request): bool
    {
        if ($this->tierDebugService === null || $this->activeTier === null) {
            return false;
        }
        if (trim($request->getHeaderLine(self::HEADER_DEBUG_TIMING)) !== '1') {
            return false;
        }

        return $this->tierDebugService->isTierDebugActive($this->activeTier);
    }

    private function attachPdoStatementProfiler(): void
    {
        if ($this->pdo === null) {
            return;
        }

        try {
            $isPersistent = (bool) $this->pdo->getAttribute(PDO::ATTR_PERSISTENT);
            if (!$isPersistent) {
                $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ProfilingPdoStatement::class]);
            }
        } catch (PDOException $e) {
            error_log('[ServerTimingMiddleware] PDO profiler attachment skipped: ' . $e->getMessage());
        }
    }
}
