<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use LogicException;

/**
 * Generates and verifies HKDF-HMAC-SHA256 one-click confirmation and webhook tokens
 * accepted by the isolated zero-DB DMZ endpoint `public/w/gate.php` (`INF-04`).
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service
 */
final readonly class GatekeeperTokenService
{
    private const string HKDF_INFO = 'ammonly-public-gatekeeper-token-v1';
    public const int DEFAULT_TTL_SECONDS = 86400;

    public function __construct(
        private ?string $explicitSecret = null,
        private ?string $projectRoot = null,
    ) {
    }

    /**
     * Issues a URL-safe signed token (`<base64urlPayload>.<hmacHex>`) with anti-replay `nonce` and `exp`.
     *
     * @param array<string, mixed> $claims
     */
    public function issueToken(array $claims, int $ttlSeconds = self::DEFAULT_TTL_SECONDS, ?int $now = null): string
    {
        $signingKey = $this->resolveSigningKey();
        if ($signingKey === '') {
            throw new LogicException('Gatekeeper signing key is not configured.');
        }

        $issuedAt = $now ?? time();
        $payload = array_merge($claims, [
            'iat'   => $issuedAt,
            'exp'   => $issuedAt + max(1, $ttlSeconds),
            'nonce' => isset($claims['nonce']) && is_string($claims['nonce']) && trim($claims['nonce']) !== ''
                ? trim($claims['nonce'])
                : bin2hex(random_bytes(16)),
        ]);

        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $encodedPayload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encodedPayload, $signingKey);

        return $encodedPayload . '.' . $signature;
    }

    /**
     * Builds a relative `/w/gate.php?t=...` path ready to attach to a configured base domain.
     *
     * @param array<string, mixed> $claims
     */
    public function buildRelativeGatePath(array $claims, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): string
    {
        return '/w/gate.php?t=' . rawurlencode($this->issueToken($claims, $ttlSeconds));
    }

    /**
     * Verifies token signature and expiration window without mutating filesystem replay locks.
     *
     * @return array<string, mixed>|null
     */
    public function verifyToken(string $token, ?int $now = null): ?array
    {
        $signingKey = $this->resolveSigningKey();
        $parts = explode('.', trim($token), 2);
        if ($signingKey === '' || count($parts) !== 2) {
            return null;
        }

        [$encodedPayload, $signature] = $parts;
        $expected = hash_hmac('sha256', $encodedPayload, $signingKey);
        if (!hash_equals($expected, strtolower($signature))) {
            return null;
        }

        $decodedJson = base64_decode(strtr($encodedPayload, '-_', '+/'), true);
        $payload = $decodedJson !== false ? json_decode($decodedJson, true) : null;
        $currentTime = $now ?? time();
        $isValidPayload = is_array($payload)
            && isset($payload['exp'])
            && (int) $payload['exp'] >= $currentTime
            && (!array_key_exists('wid', $payload) || (is_int($payload['wid']) && $payload['wid'] > 0));

        return $isValidPayload ? $payload : null;
    }

    public function resolveSigningKey(): string
    {
        if ($this->explicitSecret !== null && trim($this->explicitSecret) !== '') {
            return trim($this->explicitSecret);
        }

        $dedicated = trim((string) (getenv('GATEKEEPER_SECRET') ?: ($_ENV['GATEKEEPER_SECRET'] ?? '')));
        if ($dedicated !== '') {
            return $dedicated;
        }

        $masterKey = $this->projectRoot === null ? (AppSecretKeyResolver::resolveMasterKey() ?? '') : '';
        if ($masterKey === '') {
            $root = $this->projectRoot ?? dirname(__DIR__, 6);
            $securityFile = rtrim($root, '/\\') . '/config/settings/security.php';
            if (is_file($securityFile)) {
                $secConfig = require $securityFile;
                $masterKey = is_array($secConfig) && isset($secConfig['app_key'])
                    ? trim((string) $secConfig['app_key'])
                    : '';
            }
        }

        return $masterKey !== ''
            ? bin2hex(hash_hkdf('sha256', $masterKey, 32, self::HKDF_INFO))
            : '';
    }
}
