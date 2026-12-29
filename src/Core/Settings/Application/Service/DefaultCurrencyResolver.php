<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Domain\Repository\BaseCurrencyQueryRepositoryInterface;
use App\Core\Settings\Infrastructure\Repository\SqlBaseCurrencyQueryRepository;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Tier-agnostic resolver for the active scope's default currency code.
 *
 * Resolution order (zero checks on tier name or tier ID):
 * 1. Active Currencies module table (`{prefix}mod_currencies_records`) where `is_base = 1` (and active/available).
 * 2. Central Parameters setting (`default_currency` via `RuntimeSettingResolver` -> `{prefix}core_settings_records`).
 * 3. Caller-supplied fallback code (`''` by default).
 */
final class DefaultCurrencyResolver implements ResettableCacheInterface
{
    private const string SETTING_DEFAULT_CURRENCY = 'default_currency';

    private static ?PDO $cachedDefaultPdo = null;
    private static bool $defaultPdoProbed = false;

    public static function resetMemoryState(): void
    {
        self::$cachedDefaultPdo = null;
        self::$defaultPdoProbed = false;
    }

    public static function resolve(
        PDO|BaseCurrencyQueryRepositoryInterface|null $pdo = null,
        ?string $tablePrefix = null,
        string $fallback = '',
    ): string {
        $effectivePdo = self::resolveEffectivePdo($pdo);
        $prefix = self::resolvePrefix($effectivePdo, $tablePrefix);
        $repo = self::resolveCurrencyRepository($pdo, $effectivePdo);

        if ($repo !== null && $prefix !== '') {
            $moduleBaseCode = $repo->findActiveBaseCurrencyCode($prefix);
            if ($moduleBaseCode !== null) {
                return $moduleBaseCode;
            }
        }

        $paramCode = trim(RuntimeSettingResolver::getString(
            self::SETTING_DEFAULT_CURRENCY,
            $effectivePdo,
            $prefix !== '' ? $prefix : null,
            $fallback
        ));

        return $paramCode !== '' ? strtoupper($paramCode) : strtoupper(trim($fallback));
    }

    private static function resolveEffectivePdo(PDO|BaseCurrencyQueryRepositoryInterface|null $source): ?PDO
    {
        if ($source instanceof PDO) {
            return $source;
        }

        return $source === null ? self::resolveDefaultPdoOnce() : null;
    }

    private static function resolveCurrencyRepository(
        PDO|BaseCurrencyQueryRepositoryInterface|null $source,
        ?PDO $effectivePdo,
    ): ?BaseCurrencyQueryRepositoryInterface {
        if ($source instanceof BaseCurrencyQueryRepositoryInterface) {
            return $source;
        }

        return $effectivePdo !== null ? new SqlBaseCurrencyQueryRepository($effectivePdo) : null;
    }

    public static function resolveBootstrapDefault(string $fallback = ''): string
    {
        return strtoupper(trim(RuntimeSettingResolver::getBootstrapString(self::SETTING_DEFAULT_CURRENCY, $fallback)));
    }

    private static function resolveDefaultPdoOnce(): ?PDO
    {
        if (!self::$defaultPdoProbed) {
            self::$defaultPdoProbed = true;
            self::$cachedDefaultPdo = FallbackPdoResolver::resolveDefaultConnection();
        }

        return self::$cachedDefaultPdo;
    }

    private static function resolvePrefix(?PDO $pdo, ?string $explicitPrefix): string
    {
        $trimmed = trim((string) ($explicitPrefix ?? ''));
        if ($trimmed !== '') {
            return rtrim($trimmed, '_') . '_';
        }

        try {
            return (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        } catch (Exception $e) {
            error_log('[DefaultCurrencyResolver] Prefix lookup fallback: ' . $e->getMessage());

            return '';
        }
    }
}
