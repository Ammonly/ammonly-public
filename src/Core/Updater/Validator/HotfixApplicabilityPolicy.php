<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Validator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Dto\UpdateManifestDto;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Binds a signed hotfix to the release it was built for and to a bounded lifetime.
 *
 * A hotfix carries whole files. Without this binding every hotfix ever signed would stay valid on every later
 * release, so replaying an old one could roll a file back to a vulnerable revision (or delete newer files) while
 * all signature checks still pass. `from_version`, `signed_at` and `valid_until` are part of the signed payload.
 *
 * @package App\Core\Updater\Validator
 */
final readonly class HotfixApplicabilityPolicy
{
    public const int MAX_VALIDITY_DAYS = 180;

    public function __construct(private ?DateTimeImmutable $now = null)
    {
    }

    /**
     * @return list<string> Validation errors; empty when the hotfix may be applied to the installed release.
     */
    public function validate(UpdateManifestDto $manifest, ?string $installedVersion): array
    {
        return [
            ...$this->validateBaseVersion($manifest, $installedVersion),
            ...$this->validateLifetime($manifest),
        ];
    }

    /** @return list<string> */
    private function validateBaseVersion(UpdateManifestDto $manifest, ?string $installedVersion): array
    {
        $base = self::normalizeVersion($manifest->fromVersion);
        $installed = self::normalizeVersion($installedVersion);
        $error = match (true) {
            $base === ''      => 'Hotfix manifest must declare from_version (the release the hotfix was built for).',
            $installed === '' => 'Installed system version is unknown, so the hotfix base release cannot be verified.',
            version_compare($base, $installed, '==') => null,
            default           => sprintf(
                'Hotfix was built for release %s and cannot be applied to installed release %s.',
                $base,
                $installed
            ),
        };

        return $error !== null ? [$error] : [];
    }

    /** @return list<string> */
    private function validateLifetime(UpdateManifestDto $manifest): array
    {
        $signedAt = self::parseInstant($manifest->signedAt);
        $validUntil = self::parseInstant($manifest->validUntil);
        if ($signedAt === null || $validUntil === null) {
            return ['Hotfix manifest must declare valid signed_at and valid_until timestamps.'];
        }
        $errors = [];
        if ($validUntil->getTimestamp() - $signedAt->getTimestamp() > self::MAX_VALIDITY_DAYS * 86400) {
            $errors[] = sprintf('Hotfix validity window exceeds the maximum of %d days.', self::MAX_VALIDITY_DAYS);
        }
        if (($this->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'))) > $validUntil) {
            $errors[] = sprintf('Hotfix expired at %s and can no longer be applied.', (string) $manifest->validUntil);
        }

        return $errors;
    }

    private static function normalizeVersion(?string $version): string
    {
        return ltrim(trim((string) $version), 'vV');
    }

    private static function parseInstant(?string $value): ?DateTimeImmutable
    {
        $instant = $value !== null && trim($value) !== ''
            ? date_create_immutable($value, new DateTimeZone('UTC'))
            : false;

        return $instant instanceof DateTimeImmutable ? $instant : null;
    }
}
