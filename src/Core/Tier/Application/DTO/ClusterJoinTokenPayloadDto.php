<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;

/**
 * Immutable payload encoded inside a single-use Proxmox-style cluster Join Token (`AMMONLY-JOIN-v1:<base64url>`).
 *
 * @package App\Core\Tier\Application\DTO
 */
final readonly class ClusterJoinTokenPayloadDto
{
    public const string TOKEN_PREFIX = 'AMMONLY-JOIN-v1:';

    public function __construct(
        public AppTier $tier,
        public string $nodeUuid,
        public string $webUrl,
        public string $apiBaseUrl,
        public string $algorithm,
        public string $publicKey,
        public string $fingerprint,
        public string $joinSecret,
        public int $expiresAt,
        public ?string $tlsCertFingerprint = null,
    ) {
        if (
            trim($nodeUuid) === ''
            || trim($publicKey) === ''
            || trim($fingerprint) === ''
            || trim($joinSecret) === ''
        ) {
            throw new InvalidArgumentException('Cluster join token payload contains empty cryptographic identity.');
        }
        if (trim($webUrl) === '' || trim($apiBaseUrl) === '') {
            throw new InvalidArgumentException('Cluster join token payload requires valid web and API URLs.');
        }
    }

    /**
     * Encodes the payload into a compact copy-pasteable `AMMONLY-JOIN-v1:<base64url>` string.
     */
    public function encode(): string
    {
        $json = json_encode([
            'v'    => 1,
            'tier' => $this->tier->value,
            'uuid' => $this->nodeUuid,
            'web'  => $this->webUrl,
            'api'  => $this->apiBaseUrl,
            'alg'  => $this->algorithm,
            'pub'  => $this->publicKey,
            'fp'   => $this->fingerprint,
            'tls'  => $this->tlsCertFingerprint,
            'sec'  => $this->joinSecret,
            'exp'  => $this->expiresAt,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $b64Url = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return self::TOKEN_PREFIX . $b64Url;
    }

    /**
     * Decodes and validates a raw `AMMONLY-JOIN-v1:<base64url>` string.
     */
    public static function decode(string $rawToken): self
    {
        $trimmed = trim($rawToken);
        if (!str_starts_with($trimmed, self::TOKEN_PREFIX)) {
            throw new InvalidArgumentException('Invalid Join Token prefix. Expected AMMONLY-JOIN-v1: token.');
        }

        $encoded = substr($trimmed, strlen(self::TOKEN_PREFIX));
        $padded = strtr($encoded, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $rawJson = base64_decode($padded, true);
        if ($rawJson === false || !json_validate($rawJson)) {
            throw new InvalidArgumentException('Malformed base64url payload inside Join Token.');
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($rawJson, true);

        return self::fromDecodedArray($data);
    }

    /**
     * Checks whether the token has expired relative to the given UNIX timestamp.
     */
    public function isExpired(?int $now = null): bool
    {
        return $this->expiresAt < ($now ?? time());
    }

    /**
     * Returns safe preview metadata without exposing the one-time `joinSecret`.
     *
     * @return array<string, mixed>
     */
    public function toPublicPreviewArray(?int $now = null): array
    {
        return [
            'tier'                 => $this->tier->value,
            'tier_id'              => $this->tier->tierId(),
            'tier_name'            => $this->tier->displayName(),
            'node_uuid'            => $this->nodeUuid,
            'web_url'              => $this->webUrl,
            'api_base_url'         => $this->apiBaseUrl,
            'algorithm'            => $this->algorithm,
            'fingerprint'          => $this->fingerprint,
            'tls_cert_fingerprint' => $this->tlsCertFingerprint,
            'expires_at'           => date('Y-m-d H:i:s', $this->expiresAt),
            'is_expired'           => $this->isExpired($now),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function fromDecodedArray(array $data): self
    {
        if ((int) ($data['v'] ?? 0) !== 1) {
            throw new InvalidArgumentException('Unsupported Join Token protocol version.');
        }

        $tier = AppTier::tryFromProfile((string) ($data['tier'] ?? ''));
        if ($tier === null) {
            throw new InvalidArgumentException('Invalid architectural tier encoded inside Join Token.');
        }

        $tls = isset($data['tls']) && is_string($data['tls']) && trim($data['tls']) !== ''
            ? trim($data['tls'])
            : null;

        return new self(
            tier: $tier,
            nodeUuid: (string) ($data['uuid'] ?? ''),
            webUrl: (string) ($data['web'] ?? ''),
            apiBaseUrl: (string) ($data['api'] ?? ''),
            algorithm: (string) ($data['alg'] ?? 'ed25519'),
            publicKey: (string) ($data['pub'] ?? ''),
            fingerprint: (string) ($data['fp'] ?? ''),
            joinSecret: (string) ($data['sec'] ?? ''),
            expiresAt: (int) ($data['exp'] ?? 0),
            tlsCertFingerprint: $tls,
        );
    }
}
