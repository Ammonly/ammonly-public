<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Sync\Infrastructure\Security\SyncPeerHmacSigner;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Synchronization Execution Context.
 *
 * Provides execution state management and echo-loop prevention between tiers.
 * Guarantees that records mutated by authenticated inbound REST API sync do not trigger cascading outbound events.
 *
 * @package App\Core\Sync\Application\Service
 */
final class SyncExecutionContext implements ResettableCacheInterface
{
    public const string HEADER_SYNC_ORIGIN = 'X-Sync-Origin';
    public const string HEADER_SYNC_TRACE_ID = 'X-Sync-Trace-Id';
    public const string ORIGIN_PANEL = 'panel';
    public const string ATTR_SYNC_HMAC_VERIFIED = 'sync_hmac_verified';

    private const array TRUSTED_SYNC_SCOPES = ['system', 'cluster:sync'];

    /** @var array<string, int> Re-entrant refcount for in-flight suppressed mutations keyed by "module:id". */
    private static array $inFlight = [];

    /** @var bool Global suppression flag. */
    private static bool $globallySuppressed = false;

    /** @var bool Inbound HTTP sync execution flag preventing outbound re-broadcast. */
    private static bool $originatingFromSync = false;

    /** @var int Re-entrant depth counter for tier-local cache eviction / PII scrubbing on On-Demand tiers. */
    private static int $localEvictionDepth = 0;

    public static function resetMemoryState(): void
    {
        self::reset();
    }

    /**
     * Indicates whether execution is currently performing a tier-local cache eviction or PII scrub.
     */
    public static function isLocalCacheEviction(): bool
    {
        return self::$localEvictionDepth > 0;
    }

    /**
     * Determines whether mutation processing should be skipped for this record.
     */
    public static function isSuppressed(string $module, int $recordId): bool
    {
        if (self::$globallySuppressed || self::$localEvictionDepth > 0) {
            return true;
        }

        $key = self::buildKey($module, $recordId);

        return (self::$inFlight[$key] ?? 0) > 0;
    }

    /**
     * Inspects execution context or authenticated HTTP request to verify if it originated from a sync peer.
     *
     * Raw HTTP headers without verified token (`system`/`cluster:sync`) or valid HMAC signature are ignored.
     */
    public static function isOriginatingFromSync(?ServerRequestInterface $request = null): bool
    {
        if (self::$originatingFromSync || self::$globallySuppressed) {
            return true;
        }
        if ($request === null) {
            return false;
        }

        return $request->getAttribute(self::ATTR_SYNC_HMAC_VERIFIED) === true
            || self::hasTrustedTokenSyncHeaders($request);
    }

    private static function hasTrustedTokenSyncHeaders(ServerRequestInterface $request): bool
    {
        if ($request->getAttribute('auth_type') !== 'token') {
            return false;
        }

        $scopes = $request->getAttribute('scopes');
        $scopeList = is_array($scopes) ? $scopes : [];
        $hasSyncScope = false;
        foreach (self::TRUSTED_SYNC_SCOPES as $trustedScope) {
            if (in_array($trustedScope, $scopeList, true)) {
                $hasSyncScope = true;
                break;
            }
        }
        if (!$hasSyncScope) {
            return false;
        }

        $origin = trim($request->getHeaderLine(self::HEADER_SYNC_ORIGIN));
        $traceId = trim($request->getHeaderLine(self::HEADER_SYNC_TRACE_ID));

        return $origin === self::ORIGIN_PANEL || $traceId !== '';
    }

    /**
     * Verifies HMAC-SHA256 sync peer headers and marks the PSR-7 request attribute when authentic.
     */
    public static function verifyAndMarkHmac(
        ServerRequestInterface $request,
        string $signingKey,
        ?string $rawBody = null,
        ?int $now = null,
        ?\App\Core\Security\Cryptography\NonceCacheInterface $nonceCache = null,
    ): ServerRequestInterface {
        if (SyncPeerHmacSigner::verifyRequest($request, $signingKey, $rawBody, $now, $nonceCache)) {
            return $request->withAttribute(self::ATTR_SYNC_HMAC_VERIFIED, true);
        }

        return $request;
    }

    /**
     * Marks entity mutation as in-flight sync operation (re-entrant refcount).
     */
    public static function enter(string $module, int $recordId): void
    {
        $key = self::buildKey($module, $recordId);
        self::$inFlight[$key] = (self::$inFlight[$key] ?? 0) + 1;
        RuntimeMemoryRegistry::register(self::class);
    }

    /**
     * Releases one depth level of in-flight entity sync suppression.
     */
    public static function leave(string $module, int $recordId): void
    {
        $key = self::buildKey($module, $recordId);
        $depth = (self::$inFlight[$key] ?? 0) - 1;
        if ($depth > 0) {
            self::$inFlight[$key] = $depth;
        } else {
            unset(self::$inFlight[$key]);
        }
    }

    /**
     * Executes an inbound HTTP sync mutation scope while suppressing outbound re-broadcast.
     *
     * @template T
     * @param callable(): T               $action
     * @param ServerRequestInterface|null $request
     * @return T
     */
    public static function run(callable $action, ?ServerRequestInterface $request = null): mixed
    {
        unset($request);
        $previous = self::$originatingFromSync;
        self::$originatingFromSync = true;
        RuntimeMemoryRegistry::register(self::class);

        try {
            return $action();
        } finally {
            self::$originatingFromSync = $previous;
        }
    }

    /**
     * Executes callable with global sync suppression enabled.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public static function runSuppressed(callable $action): mixed
    {
        $previous = self::$globallySuppressed;
        self::$globallySuppressed = true;
        RuntimeMemoryRegistry::register(self::class);

        try {
            return $action();
        } finally {
            self::$globallySuppressed = $previous;
        }
    }

    /**
     * Executes a tier-local cache eviction or PII scrub on an On-Demand tier while suppressing
     * outbound outbox events and local CRUD audit snapshot capture.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public static function runLocalEviction(string $module, int $recordId, callable $action): mixed
    {
        self::$localEvictionDepth++;
        self::enter($module, $recordId);
        RuntimeMemoryRegistry::register(self::class);

        try {
            return $action();
        } finally {
            self::leave($module, $recordId);
            self::$localEvictionDepth = max(0, self::$localEvictionDepth - 1);
        }
    }

    /**
     * Resets execution context state (for unit testing and clean request isolation).
     */
    public static function reset(): void
    {
        self::$inFlight = [];
        self::$globallySuppressed = false;
        self::$originatingFromSync = false;
        self::$localEvictionDepth = 0;
    }

    private static function buildKey(string $module, int $recordId): string
    {
        return strtolower($module) . ':' . $recordId;
    }
}
