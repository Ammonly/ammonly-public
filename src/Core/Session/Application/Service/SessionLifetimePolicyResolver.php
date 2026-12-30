<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Session\Domain\Repository\SessionSettingQueryRepositoryInterface;
use App\Core\Session\Infrastructure\Repository\SqlSessionSettingQueryRepository;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Single authoritative source of truth for session idle timeout, warning lead, and absolute lifetime (#662).
 *
 * Guarantees identical lifetime semantics across `SqlSessionHandler`, `SessionSecurityValidator`,
 * `CleanupExpiredSessionsTask`, and frontend idle warning countdowns across all 4 tiers.
 */
final readonly class SessionLifetimePolicyResolver
{
    public const string KEY_IDLE_TIMEOUT = 'session_idle_timeout';
    public const string KEY_STOREFRONT_IDLE_TIMEOUT = 'cms.session_idle_timeout';
    public const string KEY_LEGACY_LIFETIME = 'session_lifetime_seconds';
    public const string KEY_ABSOLUTE_LIFETIME = 'session_absolute_lifetime_seconds';
    public const string KEY_WARNING_LEAD = 'session_warning_lead_seconds';
    public const int DEFAULT_IDLE_TIMEOUT_SECONDS = 1800;
    public const int DEFAULT_STOREFRONT_IDLE_TIMEOUT_SECONDS = 1800;
    public const int MAX_IDLE_TIMEOUT_SECONDS = 604_800;
    public const int DEFAULT_ABSOLUTE_LIFETIME_SECONDS = 43_200;
    public const int MAX_ABSOLUTE_LIFETIME_SECONDS = 2_592_000;
    public const int DEFAULT_WARNING_LEAD_SECONDS = 60;
    public const int MIN_WARNING_LEAD_SECONDS = 15;
    public const int MAX_WARNING_LEAD_SECONDS = 600;

    public static function resolveIdleTimeout(
        PDO|SessionSettingQueryRepositoryInterface|null $pdo,
        string $prefix,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        $fromRepo = self::resolvePositiveIdleFromRepo($settingsRepository);
        if ($fromRepo > 0) {
            return min(self::MAX_IDLE_TIMEOUT_SECONDS, $fromRepo);
        }
        $fromSource = $pdo !== null ? self::resolvePositiveIdleFromSource($pdo, $prefix) : 0;
        if ($fromSource > 0) {
            return min(self::MAX_IDLE_TIMEOUT_SECONDS, $fromSource);
        }

        return min(self::MAX_IDLE_TIMEOUT_SECONDS, self::resolveBootstrapIdleDefault($prefix));
    }

    public static function resolveWarningLeadSeconds(
        PDO|SessionSettingQueryRepositoryInterface|null $pdo,
        string $prefix,
        ?int $effectiveIdleSeconds = null,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        $idle = $effectiveIdleSeconds ?? self::resolveIdleTimeout($pdo, $prefix, $settingsRepository);
        $configured = $settingsRepository?->getInt(self::KEY_WARNING_LEAD, 0) ?? 0;
        if ($configured <= 0 && $pdo instanceof PDO) {
            $configured = RuntimeSettingResolver::getInt(
                self::KEY_WARNING_LEAD,
                $pdo,
                $prefix,
                maxBound: self::MAX_WARNING_LEAD_SECONDS
            );
        } elseif ($configured <= 0 && $pdo instanceof SessionSettingQueryRepositoryInterface) {
            $direct = $pdo->findPositiveTierSettingInt($prefix, self::KEY_WARNING_LEAD);
            $configured = $direct > 0 ? min(self::MAX_WARNING_LEAD_SECONDS, $direct) : 0;
        }
        $rawLead = $configured > 0
            ? $configured
            : RuntimeSettingResolver::getBootstrapInt(self::KEY_WARNING_LEAD, self::DEFAULT_WARNING_LEAD_SECONDS);
        $upperBound = min(self::MAX_WARNING_LEAD_SECONDS, max(self::MIN_WARNING_LEAD_SECONDS, intdiv($idle, 2)));

        return min($upperBound, max(self::MIN_WARNING_LEAD_SECONDS, $rawLead));
    }

    public static function resolveAbsoluteLifetime(
        PDO|SessionSettingQueryRepositoryInterface|null $pdo,
        string $prefix,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        $configured = $settingsRepository?->getInt(self::KEY_ABSOLUTE_LIFETIME, 0) ?? 0;
        if ($configured <= 0 && $pdo instanceof PDO) {
            $configured = RuntimeSettingResolver::getInt(
                self::KEY_ABSOLUTE_LIFETIME,
                $pdo,
                $prefix,
                maxBound: self::MAX_ABSOLUTE_LIFETIME_SECONDS
            );
        } elseif ($configured <= 0 && $pdo instanceof SessionSettingQueryRepositoryInterface) {
            $configured = $pdo->findPositiveTierSettingInt($prefix, self::KEY_ABSOLUTE_LIFETIME);
        }
        $effective = $configured > 0
            ? $configured
            : RuntimeSettingResolver::getBootstrapInt(
                self::KEY_ABSOLUTE_LIFETIME,
                self::DEFAULT_ABSOLUTE_LIFETIME_SECONDS
            );

        return min(self::MAX_ABSOLUTE_LIFETIME_SECONDS, $effective);
    }

    private static function resolvePositiveIdleFromRepo(?SettingsRepositoryInterface $repo): int
    {
        if ($repo === null) {
            return 0;
        }
        $idle = $repo->getInt(self::KEY_IDLE_TIMEOUT, 0);

        return $idle > 0 ? $idle : $repo->getInt(self::KEY_LEGACY_LIFETIME, 0);
    }

    private static function resolvePositiveIdleFromSource(
        PDO|SessionSettingQueryRepositoryInterface $source,
        string $prefix,
    ): int {
        $settingQuery = $source instanceof PDO ? new SqlSessionSettingQueryRepository($source) : $source;
        if (self::isStorefrontPrefix($prefix) || !$source instanceof PDO) {
            $directIdle = $settingQuery->findPositiveTierSettingInt($prefix, self::KEY_IDLE_TIMEOUT);

            return $directIdle > 0
                ? $directIdle
                : $settingQuery->findPositiveTierSettingInt($prefix, self::KEY_LEGACY_LIFETIME);
        }
        $rawIdle = RuntimeSettingResolver::getString(self::KEY_IDLE_TIMEOUT, $source, $prefix, '');
        if (is_numeric($rawIdle) && (int) $rawIdle > 0) {
            return (int) $rawIdle;
        }
        $rawLegacy = RuntimeSettingResolver::getString(self::KEY_LEGACY_LIFETIME, $source, $prefix, '');

        return is_numeric($rawLegacy) && (int) $rawLegacy > 0 ? (int) $rawLegacy : 0;
    }

    private static function resolveBootstrapIdleDefault(string $prefix): int
    {
        if (self::isStorefrontPrefix($prefix)) {
            return RuntimeSettingResolver::getBootstrapInt(
                self::KEY_STOREFRONT_IDLE_TIMEOUT,
                self::DEFAULT_STOREFRONT_IDLE_TIMEOUT_SECONDS
            );
        }

        return RuntimeSettingResolver::getBootstrapInt(self::KEY_IDLE_TIMEOUT, self::DEFAULT_IDLE_TIMEOUT_SECONDS);
    }

    private static function isStorefrontPrefix(string $prefix): bool
    {
        $normPrefix = rtrim(strtolower(trim($prefix)), '_') . '_';

        return AppTier::tryFromPrefix($normPrefix)?->hasCapability('cms') === true;
    }
}
