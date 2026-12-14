<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Audit\Application\Service\SecurityAuditLogger;
use App\Core\Security\Http\ClientIpResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Anti-Scraping Pagination Cap & Hourly Record Extraction Quota Middleware (`ASVS 5.0` V14).
 *
 * Enforces:
 * 1. Bounded `limit` / `per_page` (`1..100`) per API query (`422` in strict mode or clamped to `1..100`).
 * 2. Atomic per-minute API key rate limiting and rolling hourly `max_records_per_hour` extraction ceiling (`429`)
 *    across both `GET` queries and `POST /.../export` endpoints.
 *
 * @package App\Core\Api\Middleware
 */
final readonly class ApiExtractionQuotaMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    public const int MAX_PAGE_LIMIT = 100;
    private const int HOUR_WINDOW_SECONDS = 3600;
    private const int MINUTE_WINDOW_SECONDS = 60;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?CacheInterface $cache = null,
        private int $defaultMaxRecordsPerHour = 10_000,
        private bool $rejectOversizedLimit = false,
        private ?SecurityAuditLogger $securityLogger = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $rateError = $this->enforceApiKeyMinuteRateLimit($request);
        if ($rateError !== null) {
            return $rateError;
        }

        $limitResult = $this->enforcePaginationBounds($request);
        if ($limitResult instanceof ResponseInterface) {
            return $limitResult;
        }

        return ($this->cache === null || !$this->shouldTrackExtractionQuota($limitResult))
            ? $handler->handle($limitResult)
            : $this->executeWithHourlyQuota($limitResult, $handler);
    }

    private function shouldTrackExtractionQuota(ServerRequestInterface $request): bool
    {
        $method = strtoupper($request->getMethod());
        if ($method === 'GET') {
            return true;
        }

        return $method === 'POST' && preg_match('#/export(?:/|$)#i', $request->getUri()->getPath()) === 1;
    }

    private function enforceApiKeyMinuteRateLimit(ServerRequestInterface $request): ?ResponseInterface
    {
        $apiKey = $request->getAttribute('api_key');
        if (!$apiKey instanceof ApiKey || $this->cache === null) {
            return null;
        }
        $minSlot = intdiv(time(), self::MINUTE_WINDOW_SECONDS);
        $tierId = (int) ($request->getAttribute('tier_id') ?? 1);
        $rlKey = sprintf('api_key_rl_t%d_k%d_m%d', $tierId, $apiKey->id, $minSlot);
        $cap = max(1, $apiKey->rateLimit);
        $allowed = $this->atomicIncrementIfBelowCap($rlKey, 1, $cap, self::MINUTE_WINDOW_SECONDS);
        if (!$allowed) {
            $this->logQuotaIncident($request);

            return $this->jsonError(
                $this->responseFactory,
                sprintf('API key rate limit (%d requests/minute) exceeded.', $cap),
                429,
                ['code' => 'API_KEY_RATE_LIMIT_EXCEEDED']
            )->withHeader('Retry-After', (string) self::MINUTE_WINDOW_SECONDS);
        }

        return null;
    }

    private function executeWithHourlyQuota(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        [$bucketKey, $maxPerHour] = $this->resolveActorQuotaTarget($request);
        $currentCount = (int) ($this->cache?->get($bucketKey) ?? 0);
        if ($currentCount >= $maxPerHour) {
            $this->logQuotaIncident($request);

            return $this->jsonError(
                $this->responseFactory,
                sprintf('Hourly record extraction quota (%d records/hour) exceeded.', $maxPerHour),
                429,
                ['code' => 'EXTRACTION_QUOTA_EXCEEDED']
            )->withHeader('Retry-After', (string) self::HOUR_WINDOW_SECONDS);
        }

        $response = $handler->handle($request);
        $extracted = $this->countReturnedRecords($response);
        if ($extracted > 0) {
            $this->atomicAddCounter($bucketKey, $extracted, self::HOUR_WINDOW_SECONDS);
        }

        return $response;
    }

    private function enforcePaginationBounds(
        ServerRequestInterface $request,
    ): ServerRequestInterface|ResponseInterface {
        $query = $request->getQueryParams();
        $modified = false;

        foreach (['limit', 'per_page', 'perPage'] as $param) {
            if (!isset($query[$param]) || !is_numeric($query[$param])) {
                continue;
            }
            $requested = (int) $query[$param];
            $boundResult = $this->applySinglePaginationBound($param, $requested);
            if ($boundResult instanceof ResponseInterface) {
                return $boundResult;
            }
            if ($boundResult !== null) {
                $query[$param] = $boundResult;
                $modified = true;
            }
        }

        return $modified ? $request->withQueryParams($query) : $request;
    }

    private function applySinglePaginationBound(string $param, int $requested): int|ResponseInterface|null
    {
        if ($requested < 1) {
            return $this->rejectOversizedLimit
                ? $this->jsonError(
                    $this->responseFactory,
                    sprintf('Pagination parameter "%s" must be at least 1.', $param),
                    422,
                    ['code' => 'PAGINATION_LIMIT_INVALID']
                )
                : 1;
        }
        if ($requested > self::MAX_PAGE_LIMIT) {
            return $this->rejectOversizedLimit
                ? $this->jsonError(
                    $this->responseFactory,
                    sprintf('Pagination parameter "%s" cannot exceed %d.', $param, self::MAX_PAGE_LIMIT),
                    422,
                    ['code' => 'PAGINATION_LIMIT_EXCEEDED']
                )
                : self::MAX_PAGE_LIMIT;
        }

        return null;
    }

    private function atomicIncrementIfBelowCap(string $key, int $delta, int $cap, int $ttl): bool
    {
        return $this->withKeyLock($key, function () use ($key, $delta, $cap, $ttl): bool {
            $used = (int) ($this->cache?->get($key) ?? 0);
            if ($used >= $cap) {
                return false;
            }
            $this->cache?->set($key, $used + $delta, $ttl);

            return true;
        });
    }

    private function atomicAddCounter(string $key, int $delta, int $ttl): void
    {
        $this->withKeyLock($key, function () use ($key, $delta, $ttl): bool {
            $latest = (int) ($this->cache?->get($key) ?? 0);
            $this->cache?->set($key, $latest + $delta, $ttl);

            return true;
        });
    }

    /**
     * Serializes cache read-modify-write per key via OS-level advisory flock to prevent counter race conditions.
     *
     * @param callable(): bool $criticalSection
     */
    private function withKeyLock(string $key, callable $criticalSection): bool
    {
        $lockDir = sys_get_temp_dir() . '/ammonly_quota_locks';
        if (!\App\Shared\Infrastructure\Filesystem\SafeDirectory::ensureIfWritable($lockDir, 0700)) {
            return $criticalSection();
        }
        $lockFile = $lockDir . '/' . hash('sha256', $key) . '.lock';
        $handle = fopen($lockFile, 'c');
        if ($handle === false) {
            return $criticalSection();
        }

        try {
            flock($handle, LOCK_EX);

            return $criticalSection();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{0: string, 1: int} */
    private function resolveActorQuotaTarget(ServerRequestInterface $request): array
    {
        $hourSlot = intdiv(time(), self::HOUR_WINDOW_SECONDS);
        $tierId = (int) ($request->getAttribute('tier_id') ?? 1);
        $apiKey = $request->getAttribute('api_key');

        if ($apiKey instanceof ApiKey) {
            return [
                sprintf('api_quota_t%d_k%d_h%d', $tierId, $apiKey->id, $hourSlot),
                max(1, $apiKey->maxRecordsPerHour),
            ];
        }

        $userId = (int) ($request->getAttribute('user_id') ?? 0);

        return [
            sprintf('api_quota_t%d_u%d_h%d', $tierId, $userId, $hourSlot),
            max(1, $this->defaultMaxRecordsPerHour),
        ];
    }

    private function countReturnedRecords(ResponseInterface $response): int
    {
        $stream = $response->getBody();
        if ($response->getStatusCode() !== 200 || !$stream->isSeekable()) {
            return 0;
        }
        $stream->rewind();
        $raw = (string) $stream;
        $stream->rewind();
        if ($raw !== '' && ($raw[0] === '{' || $raw[0] === '[')) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $this->extractDecodedCount($decoded) : 0;
        }

        return $raw !== '' ? $this->countDelimitedExportRows($response, $raw) : 0;
    }

    private function countDelimitedExportRows(ResponseInterface $response, string $raw): int
    {
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        $disposition = strtolower($response->getHeaderLine('Content-Disposition'));
        if (
            !str_contains($contentType, 'text/csv')
            && !str_contains($contentType, 'application/csv')
            && !str_contains($disposition, 'attachment')
        ) {
            return 0;
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($raw));

        return is_array($lines) ? max(1, count($lines) - 1) : 1;
    }

    /** @param array<int|string, mixed> $decoded */
    private function extractDecodedCount(array $decoded): int
    {
        if (array_is_list($decoded)) {
            return count($decoded);
        }
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            $nestedCount = $this->findLargestListCount($decoded['data']);

            return $nestedCount ?? (array_is_list($decoded['data']) ? count($decoded['data']) : 1);
        }

        return $this->findLargestListCount($decoded) ?? 0;
    }

    /** @param array<int|string, mixed> $bag */
    private function findLargestListCount(array $bag, int $depth = 0): ?int
    {
        if ($depth > 3) {
            return null;
        }
        foreach (['records', 'items', 'rows'] as $priorityKey) {
            if (isset($bag[$priorityKey]) && is_array($bag[$priorityKey])) {
                return count($bag[$priorityKey]);
            }
        }
        $maxCount = null;
        foreach ($bag as $value) {
            if (!is_array($value)) {
                continue;
            }
            $candidate = array_is_list($value) ? count($value) : $this->findLargestListCount($value, $depth + 1);
            if ($candidate !== null && ($maxCount === null || $candidate > $maxCount)) {
                $maxCount = $candidate;
            }
        }

        return $maxCount;
    }

    private function logQuotaIncident(ServerRequestInterface $request): void
    {
        if ($this->securityLogger === null) {
            return;
        }
        $ip = ClientIpResolver::fromEnvironment()->resolve($request);
        $reqId = $request->getAttribute('request_id');
        $this->securityLogger->logRateLimitExceeded(
            $ip,
            (string) $request->getUri(),
            is_string($reqId) ? $reqId : null
        );
    }
}
