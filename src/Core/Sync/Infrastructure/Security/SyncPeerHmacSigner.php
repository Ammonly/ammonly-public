<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Security\Cryptography\NonceCacheInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Cryptographic HMAC-SHA256 signer and verifier for cross-tier synchronization HTTP headers.
 *
 * Binds method, normalized request path + query string, correlation trace ID, timestamp replay window,
 * mandatory replay nonce, and raw body hash using the paired cluster node's `pair_signing_key`.
 *
 * @package App\Core\Sync\Infrastructure\Security
 */
final class SyncPeerHmacSigner implements ResettableCacheInterface
{
    public const string HEADER_TIMESTAMP = 'X-Sync-Timestamp';
    public const string HEADER_SIGNATURE = 'X-Sync-Signature';
    public const string HEADER_TRACE_ID = 'X-Sync-Trace-Id';
    public const string HEADER_NONCE = 'X-Sync-Nonce';
    public const int MAX_SKEW_SECONDS = 300;
    private const string PROTOCOL_PREFIX = 'AMMONLY-SYNC-HMAC-v1';
    private const int MAX_SEEN_NONCES = 2048;

    /** @var array<string, int> Bounded replay cache mapping nonce => expiry unix timestamp. */
    private static array $seenNonces = [];

    public static function resetMemoryState(): void
    {
        self::$seenNonces = [];
    }

    /**
     * Generates HMAC authentication headers for an outbound tier-to-tier sync request.
     *
     * @return array<string, string>
     */
    public static function signHeaders(
        string $method,
        string $pathWithOptionalQuery,
        string $traceId,
        string $rawBody,
        string $signingKey,
        ?int $timestamp = null,
        ?string $nonce = null,
    ): array {
        if ($signingKey === '') {
            return [];
        }

        $ts = $timestamp ?? time();
        $cleanNonce = $nonce !== null && trim($nonce) !== ''
            ? trim($nonce)
            : bin2hex(random_bytes(16));
        $canonical = self::buildCanonicalPayload(
            $ts,
            $method,
            $pathWithOptionalQuery,
            $traceId,
            $rawBody,
            $cleanNonce
        );
        $signature = hash_hmac('sha256', $canonical, $signingKey);

        return [
            self::HEADER_TIMESTAMP => (string) $ts,
            self::HEADER_NONCE     => $cleanNonce,
            self::HEADER_SIGNATURE => $signature,
        ];
    }

    /**
     * Verifies inbound sync request HMAC headers within allowed clock skew, URI path+query,
     * raw body stream, and mandatory replay nonce window.
     */
    public static function verifyRequest(
        ServerRequestInterface $request,
        string $signingKey,
        ?string $rawBody = null,
        ?int $now = null,
        ?NonceCacheInterface $nonceCache = null,
    ): bool {
        $tsHeader = trim($request->getHeaderLine(self::HEADER_TIMESTAMP));
        $sigHeader = trim($request->getHeaderLine(self::HEADER_SIGNATURE));
        $nonceHeader = trim($request->getHeaderLine(self::HEADER_NONCE));
        $currentTime = $now ?? time();
        $isValidWindow = $signingKey !== ''
            && $tsHeader !== ''
            && $sigHeader !== ''
            && $nonceHeader !== ''
            && ctype_digit($tsHeader)
            && abs($currentTime - (int) $tsHeader) <= self::MAX_SKEW_SECONDS;
        if (!$isValidWindow) {
            return false;
        }

        $body = $rawBody ?? self::resolveRawBody($request);
        $traceId = trim($request->getHeaderLine(self::HEADER_TRACE_ID));
        $uri = $request->getUri();
        $query = $uri->getQuery();
        $canonicalTarget = $uri->getPath();
        if ($query !== '') {
            $canonicalTarget .= '?' . $query;
        }

        $canonical = self::buildCanonicalPayload(
            (int) $tsHeader,
            $request->getMethod(),
            $canonicalTarget,
            $traceId,
            $body,
            $nonceHeader
        );
        $expected = hash_hmac('sha256', $canonical, $signingKey);
        if (!hash_equals($expected, strtolower($sigHeader))) {
            return false;
        }

        return self::consumeReplayNonce($nonceHeader, $currentTime, $nonceCache);
    }

    private static function consumeReplayNonce(string $nonce, int $now, ?NonceCacheInterface $nonceCache): bool
    {
        $ttl = self::MAX_SKEW_SECONDS * 2;
        if ($nonceCache !== null) {
            return $nonceCache->recordNonce('sync_hmac:' . $nonce, $ttl);
        }

        RuntimeMemoryRegistry::register(self::class);
        foreach (self::$seenNonces as $key => $exp) {
            if ($exp < $now) {
                unset(self::$seenNonces[$key]);
            }
        }
        if (isset(self::$seenNonces[$nonce])) {
            return false;
        }
        if (count(self::$seenNonces) >= self::MAX_SEEN_NONCES) {
            array_shift(self::$seenNonces);
        }
        self::$seenNonces[$nonce] = $now + $ttl;

        return true;
    }

    private static function buildCanonicalPayload(
        int $timestamp,
        string $method,
        string $pathWithOptionalQuery,
        string $traceId,
        string $rawBody,
        string $nonce,
    ): string {
        $normalizedTarget = '/' . ltrim($pathWithOptionalQuery, '/');
        $bodyHash = hash('sha256', $rawBody);

        return implode("\n", [
            self::PROTOCOL_PREFIX,
            (string) $timestamp,
            strtoupper(trim($method)),
            $normalizedTarget,
            trim($traceId),
            $bodyHash,
            $nonce,
        ]);
    }

    private static function resolveRawBody(ServerRequestInterface $request): string
    {
        $stream = $request->getBody();
        $contents = (string) $stream;
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        if ($contents !== '') {
            return $contents;
        }

        $parsed = $request->getParsedBody();
        if (is_array($parsed) && $parsed !== []) {
            $encoded = json_encode($parsed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                return $encoded;
            }
        }

        return '';
    }
}
