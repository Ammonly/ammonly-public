<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Single authoritative source of truth for session idle timeout, warning lead, and absolute lifetime (#662).
 *
 * Guarantees identical lifetime semantics across `SqlSessionHandler`, `SessionSecurityValidator`,
 * `CleanupExpiredSessionsTask`, and frontend idle warning countdowns across all 4 tiers.
 */
final readonly class SessionLifetimePolicyResolver
{
    public const string KEY_IDLE_TIMEOUT = 'session_idle_timeout';
    public const string KEY_STOREFRONT_IDLE_TIMEOUT = 'shop.session_idle_timeout';
    public const string KEY_LEGACY_LIFETIME = 'session_lifetime_seconds';
    public const string KEY_ABSOLUTE_LIFETIME = 'session_absolute_lifetime_seconds';
    public const string KEY_WARNING_LEAD = 'session_warning_lead_seconds';
    public const int DEFAULT_IDLE_TIMEOUT_SECONDS = 360;
    public const int DEFAULT_STOREFRONT_IDLE_TIMEOUT_SECONDS = 1800;
    public const int MAX_IDLE_TIMEOUT_SECONDS = 604_800;
    public const int DEFAULT_ABSOLUTE_LIFETIME_SECONDS = 43_200;
    public const int MAX_ABSOLUTE_LIFETIME_SECONDS = 2_592_000;
    public const int DEFAULT_WARNING_LEAD_SECONDS = 60;
    public const int MIN_WARNING_LEAD_SECONDS = 15;
    public const int MAX_WARNING_LEAD_SECONDS = 600;

    public static function resolveIdleTimeout(
        ?PDO $pdo,
        string $prefix,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        $fromRepo = self::resolvePositiveIdleFromRepo($settingsRepository);
        if ($fromRepo > 0) {
            return min(self::MAX_IDLE_TIMEOUT_SECONDS, $fromRepo);
        }
        $fromPdo = $pdo !== null ? self::resolvePositiveIdleFromPdo($pdo, $prefix) : 0;
        if ($fromPdo > 0) {
            return min(self::MAX_IDLE_TIMEOUT_SECONDS, $fromPdo);
        }

        return min(self::MAX_IDLE_TIMEOUT_SECONDS, self::resolveBootstrapIdleDefault($prefix));
    }

    public static function resolveWarningLeadSeconds(
        ?PDO $pdo,
        string $prefix,
        ?int $effectiveIdleSeconds = null,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        $idle = $effectiveIdleSeconds ?? self::resolveIdleTimeout($pdo, $prefix, $settingsRepository);
        $configured = $settingsRepository?->getInt(self::KEY_WARNING_LEAD, 0) ?? 0;
        if ($configured <= 0 && $pdo !== null) {
            $configured = RuntimeSettingResolver::getInt(
                self::KEY_WARNING_LEAD,
                $pdo,
                $prefix,
                maxBound: self::MAX_WARNING_LEAD_SECONDS
            );
        }
        $rawLead = $configured > 0
            ? $configured
            : RuntimeSettingResolver::getBootstrapInt(self::KEY_WARNING_LEAD, self::DEFAULT_WARNING_LEAD_SECONDS);
        $upperBound = min(self::MAX_WARNING_LEAD_SECONDS, max(self::MIN_WARNING_LEAD_SECONDS, intdiv($idle, 2)));

        return min($upperBound, max(self::MIN_WARNING_LEAD_SECONDS, $rawLead));
    }

    public static function resolveAbsoluteLifetime(
        ?PDO $pdo,
        string $prefix,
        ?SettingsRepositoryInterface $settingsRepository = null,
    ): int {
        $configured = $settingsRepository?->getInt(self::KEY_ABSOLUTE_LIFETIME, 0) ?? 0;
        if ($configured > 0) {
            return min(self::MAX_ABSOLUTE_LIFETIME_SECONDS, $configured);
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

    private static function resolvePositiveIdleFromRepo(?SettingsRepositoryInterface $repo): int
    {
        if ($repo === null) {
            return 0;
        }
        $idle = $repo->getInt(self::KEY_IDLE_TIMEOUT, 0);

        return $idle > 0 ? $idle : $repo->getInt(self::KEY_LEGACY_LIFETIME, 0);
    }

    private static function resolvePositiveIdleFromPdo(PDO $pdo, string $prefix): int
    {
        if (self::isStorefrontPrefix($prefix)) {
            $directIdle = self::queryDirectTierSetting($pdo, $prefix, self::KEY_IDLE_TIMEOUT);

            return $directIdle > 0
                ? $directIdle
                : self::queryDirectTierSetting($pdo, $prefix, self::KEY_LEGACY_LIFETIME);
        }
        $rawIdle = RuntimeSettingResolver::getString(self::KEY_IDLE_TIMEOUT, $pdo, $prefix, '');
        if (is_numeric($rawIdle) && (int) $rawIdle > 0) {
            return (int) $rawIdle;
        }
        $rawLegacy = RuntimeSettingResolver::getString(self::KEY_LEGACY_LIFETIME, $pdo, $prefix, '');

        return is_numeric($rawLegacy) && (int) $rawLegacy > 0 ? (int) $rawLegacy : 0;
    }

    private static function queryDirectTierSetting(PDO $pdo, string $prefix, string $key): int
    {
        $normPrefix = rtrim(strtolower(trim($prefix)), '_') . '_';
        $table = SqlIdentifierValidator::assertIdentifier($normPrefix . 'core_settings_records');
        $cols = SqlModuleCatalogReader::isRealDriver($pdo) ? SqlTableSchemaHelper::getTableColumns($pdo, $table) : [];
        if (!isset($cols['setting_key'], $cols['setting_value'])) {
            return 0;
        }
        $where = isset($cols['special_access'])
            ? '`setting_key` = :k AND `special_access` = 1'
            : '`setting_key` = :k';
        try {
            $stmt = $pdo->prepare("SELECT `setting_value` FROM `{$table}` WHERE {$where} LIMIT 1");
            $stmt->execute([':k' => $key]);
            $val = $stmt->fetchColumn();
            $stmt->closeCursor();

            return ($val !== false && is_numeric(trim((string) $val)) && (int) trim((string) $val) > 0)
                ? (int) trim((string) $val)
                : 0;
        } catch (PDOException $e) {
            error_log('[SessionLifetimePolicyResolver] Direct tier setting read failed: ' . $e->getMessage());
            return 0;
        }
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

        return AppTier::tryFromPrefix($normPrefix)?->isStorefront() === true;
    }
}
