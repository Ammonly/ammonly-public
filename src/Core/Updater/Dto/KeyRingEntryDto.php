<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Data Transfer Object representing a single trusted key configuration inside an UpdateKeyRing.
 *
 * @package App\Core\Updater\Dto
 */
final readonly class KeyRingEntryDto
{
    public const string ROLE_ROOT = 'root';
    public const string ROLE_RELEASE = 'release';
    public const string ROLE_HOTFIX = 'hotfix';
    public const string ROLE_SECURITY_OFFICER = 'security_officer';

    public const string STATUS_ACTIVE = 'active';
    public const string STATUS_DEPRECATED = 'deprecated';
    public const string STATUS_REVOKED = 'revoked';

    /**
     * @param list<string> $allowedPaths Optional TUF path delegation globs (empty = unrestricted code paths).
     */
    public function __construct(
        public string $keyId,
        public string $algorithm,
        public string $publicKey,
        public string $role = self::ROLE_RELEASE,
        public string $status = self::STATUS_ACTIVE,
        public ?string $validFrom = null,
        public ?string $validUntil = null,
        public array $allowedPaths = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $paths = [];
        if (is_array($data['allowed_paths'] ?? null)) {
            foreach ($data['allowed_paths'] as $rawPath) {
                if (is_string($rawPath) && trim($rawPath) !== '') {
                    $paths[] = ltrim(str_replace('\\', '/', trim($rawPath)), '/');
                }
            }
        }

        return new self(
            keyId: (string) ($data['key_id'] ?? ''),
            algorithm: strtolower((string) ($data['algorithm'] ?? 'ed25519')),
            publicKey: trim((string) ($data['public_key'] ?? '')),
            role: (string) ($data['role'] ?? self::ROLE_RELEASE),
            status: (string) ($data['status'] ?? self::STATUS_ACTIVE),
            validFrom: isset($data['valid_from']) ? (string) $data['valid_from'] : null,
            validUntil: isset($data['valid_until']) ? (string) $data['valid_until'] : null,
            allowedPaths: $paths,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'key_id'     => $this->keyId,
            'algorithm'  => $this->algorithm,
            'public_key' => $this->publicKey,
            'role'       => $this->role,
            'status'     => $this->status,
        ];
        if ($this->validFrom !== null) {
            $out['valid_from'] = $this->validFrom;
        }
        if ($this->validUntil !== null) {
            $out['valid_until'] = $this->validUntil;
        }
        if ($this->allowedPaths !== []) {
            $out['allowed_paths'] = $this->allowedPaths;
        }

        return $out;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isRevoked(): bool
    {
        return $this->status === self::STATUS_REVOKED;
    }

    public function isPathAllowed(string $relativePath): bool
    {
        if ($this->allowedPaths === []) {
            return true;
        }
        $normPath = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        foreach ($this->allowedPaths as $pattern) {
            $normPat = ltrim(str_replace('\\', '/', trim($pattern)), '/');
            if ($this->matchesPathPattern($normPath, $normPat)) {
                return true;
            }
        }

        return false;
    }

    public function isTimeValid(?string $isoTimestamp = null): bool
    {
        try {
            $utc = new DateTimeZone('UTC');
            $now = new DateTimeImmutable($isoTimestamp ?? 'now', $utc);

            return ($this->validFrom === null || $now >= new DateTimeImmutable($this->validFrom, $utc))
                && ($this->validUntil === null || $now <= new DateTimeImmutable($this->validUntil, $utc));
        } catch (Exception $e) {
            error_log('Invalid timestamp during KeyRingEntryDto time evaluation: ' . $e->getMessage());

            return false;
        }
    }

    private function matchesPathPattern(string $normPath, string $normPat): bool
    {
        if ($normPat === '**' || $normPat === $normPath) {
            return true;
        }
        if (str_ends_with($normPat, '/**')) {
            $prefix = substr($normPat, 0, -3);

            return $normPath === $prefix || str_starts_with($normPath, $prefix . '/');
        }
        $singleStarPrefix = str_ends_with($normPat, '/*') ? substr($normPat, 0, -2) . '/' : null;

        return $singleStarPrefix !== null
            && str_starts_with($normPath, $singleStarPrefix)
            && !str_contains(substr($normPath, strlen($singleStarPrefix)), '/');
    }
}
