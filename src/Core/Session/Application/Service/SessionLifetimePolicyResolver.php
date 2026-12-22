<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use PDO;

/**
 * Single authoritative source of truth for session idle timeout and absolute lifetime resolution (#662).
 *
 * Guarantees identical lifetime semantics across `SqlSessionHandler`, `SessionSecurityValidator`,
 * and `CleanupExpiredSessionsTask` on both fresh installations and legacy upgraded instances.
 */
final readonly class SessionLifetimePolicyResolver
{
    public const string KEY_IDLE_TIMEOUT = 'session_idle_timeout';
    public const string KEY_LEGACY_LIFETIME = 'session_lifetime_seconds';
    public const string KEY_ABSOLUTE_LIFETIME = 'session_absolute_lifetime_seconds';
    public const int DEFAULT_IDLE_TIMEOUT_SECONDS = 900;
    public const int MAX_IDLE_TIMEOUT_SECONDS = 604_800;
    public const int DEFAULT_ABSOLUTE_LIFETIME_SECONDS = 43_200;
    public const int MAX_ABSOLUTE_LIFETIME_SECONDS = 2_592_000;

    /**
     * Resolves the effective idle timeout in seconds:
     * 1. Explicit `session_idle_timeout` (> 0) from injected repository or tier settings table.
     * 2. Legacy `session_lifetime_seconds` (> 0) when `session_idle_timeout` is absent.
     * 3. Declarative bootstrap default (`config/engine/limits.php`, 900s).
     */
    public static function resolveIdleTimeout(
        ?PDO $pdo,
        string $prefix,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        if ($settingsRepository !== null) {
            $idle = $settingsRepository->getInt(self::KEY_IDLE_TIMEOUT, 0);
            $configured = $idle > 0 ? $idle : $settingsRepository->getInt(self::KEY_LEGACY_LIFETIME, 0);
            if ($configured > 0) {
                return min(self::MAX_IDLE_TIMEOUT_SECONDS, $configured);
            }
        }
        $fromPdo = $pdo !== null ? self::resolvePositiveIdleFromPdo($pdo, $prefix) : 0;
        if ($fromPdo > 0) {
            return min(self::MAX_IDLE_TIMEOUT_SECONDS, $fromPdo);
        }

        return min(
            self::MAX_IDLE_TIMEOUT_SECONDS,
            RuntimeSettingResolver::getBootstrapInt(self::KEY_IDLE_TIMEOUT, self::DEFAULT_IDLE_TIMEOUT_SECONDS)
        );
    }

    private static function resolvePositiveIdleFromPdo(PDO $pdo, string $prefix): int
    {
        $rawIdle = RuntimeSettingResolver::getString(self::KEY_IDLE_TIMEOUT, $pdo, $prefix, '');
        if (is_numeric($rawIdle) && (int) $rawIdle > 0) {
            return (int) $rawIdle;
        }
        $rawLegacy = RuntimeSettingResolver::getString(self::KEY_LEGACY_LIFETIME, $pdo, $prefix, '');

        return is_numeric($rawLegacy) && (int) $rawLegacy > 0 ? (int) $rawLegacy : 0;
    }

    /**
     * Resolves the effective absolute session lifetime in seconds (`session_absolute_lifetime_seconds`).
     */
    public static function resolveAbsoluteLifetime(
        ?PDO $pdo,
        string $prefix,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        if ($settingsRepository !== null) {
            $configured = $settingsRepository->getInt(self::KEY_ABSOLUTE_LIFETIME, 0);
            if ($configured > 0) {
                return min(self::MAX_ABSOLUTE_LIFETIME_SECONDS, $configured);
            }
        }

        if ($pdo !== null) {
            return RuntimeSettingResolver::getInt(
                self::KEY_ABSOLUTE_LIFETIME,
                $pdo,
                $prefix,
                maxBound: self::MAX_ABSOLUTE_LIFETIME_SECONDS
            );
        }

        return min(
            self::MAX_ABSOLUTE_LIFETIME_SECONDS,
            RuntimeSettingResolver::getBootstrapInt(
                self::KEY_ABSOLUTE_LIFETIME,
                self::DEFAULT_ABSOLUTE_LIFETIME_SECONDS
            )
        );
    }
}
