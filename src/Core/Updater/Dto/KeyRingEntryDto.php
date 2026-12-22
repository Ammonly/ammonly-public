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

    /** @var list<string> Default safe application surface globs for unscoped `hotfix` keys. */
    private const array DEFAULT_HOTFIX_ALLOWED_PATTERNS = [
        'src/**',
        'resources/**',
        'public/**',
        'profiles/**',
        'config/routes/**',
        'extensions/release/transitions/*',
    ];

    /** @var list<string> Exact files permanently off-limits to `hotfix` signing keys. */
    private const array HOTFIX_DENIED_EXACT_FILES = [
        'manifest.json',
        'keyring_rotation.json',
        'install.sh',
        'dockerfile',
        '.htaccess',
        'public/index.php',
        'public/w/gate.php',
    ];

    /** @var list<string> Trust-anchor, updater, bootstrap, and vendor prefixes off-limits to `hotfix` keys. */
    private const array HOTFIX_DENIED_DIR_PREFIXES = [
        'config/updater',
        'src/core/updater',
        'src/core/bootstrap',
        'vendor',
        'bin',
    ];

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
        $clean = trim((string) preg_replace('#/+#', '/', str_replace('\\', '/', trim($relativePath))), '/');
        $normPath = str_starts_with(strtolower($clean), 'ammonly/') ? trim(substr($clean, 8), '/') : $clean;
        $segments = $normPath !== '' ? explode('/', $normPath) : [];
        if (
            $segments === []
            || str_contains($normPath, "\0")
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
        ) {
            return false;
        }
        if ($this->role === self::ROLE_HOTFIX && $this->isDeniedHotfixTrustAnchorPath(strtolower($normPath))) {
            return false;
        }
        $effectivePatterns = ($this->role === self::ROLE_HOTFIX && $this->allowedPaths === [])
            ? self::DEFAULT_HOTFIX_ALLOWED_PATTERNS
            : $this->allowedPaths;

        return $effectivePatterns === [] || array_any(
            $effectivePatterns,
            fn(string $pattern): bool => $this->matchesPathPattern(
                $normPath,
                trim(str_replace('\\', '/', trim($pattern)), '/')
            )
        );
    }

    private function isDeniedHotfixTrustAnchorPath(string $lowerPath): bool
    {
        if (in_array($lowerPath, self::HOTFIX_DENIED_EXACT_FILES, true) || str_ends_with($lowerPath, '/.htaccess')) {
            return true;
        }
        if (
            $lowerPath === 'config'
            || (str_starts_with($lowerPath, 'config/') && !str_starts_with($lowerPath, 'config/routes/'))
        ) {
            return true;
        }

        return array_any(
            self::HOTFIX_DENIED_DIR_PREFIXES,
            static fn(string $pfx): bool => $lowerPath === $pfx || str_starts_with($lowerPath, $pfx . '/')
        );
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
