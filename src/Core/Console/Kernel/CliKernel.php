<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Console\Kernel;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Bootstrap\Configurator\ModularAutoloadRepairer;
use App\Core\Error\CentralErrorHandler;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;
use InvalidArgumentException;
use LogicException;

/**
 * Central CLI Kernel unifying SAPI enforcement, umask hardening, extension overlay autoloading,
 * error handling, and 1..N capability-tier `--tier` argument resolution across `bin/*` entrypoints.
 *
 * @package App\Core\Console\Kernel
 */
final readonly class CliKernel
{
    private const int HARDENED_UMASK = 0027;

    /**
     * Bootstraps a CLI entrypoint with SAPI check, hardened umask, overlay autoloaders, and error handler.
     */
    public static function bootstrap(
        string $basePath,
        bool $registerErrorHandler = true,
        string $sapi = PHP_SAPI,
    ): string {
        self::assertCliSapi($sapi);
        umask(self::HARDENED_UMASK);

        $normalizedBase = rtrim($basePath, '/\\');
        ExtensionClassOverlayAutoloader::register($normalizedBase);
        ModularAutoloadRepairer::repair($normalizedBase);

        if ($registerErrorHandler) {
            CentralErrorHandler::register($normalizedBase . '/storage/logs');
        }

        return $normalizedBase;
    }

    /**
     * Asserts that execution runs exclusively under a CLI SAPI (`cli` or `phpdbg`).
     */
    public static function assertCliSapi(string $sapi = PHP_SAPI): void
    {
        if ($sapi !== 'cli' && $sapi !== 'phpdbg') {
            throw new LogicException('CLI execution only.');
        }
    }

    /**
     * Parses `--all`, `--tier=all`, `--tier=<slug>`, or `-t <slug>` across all registered `1..N` tiers.
     *
     * @param list<string>|array<int, mixed> $argv
     * @return array{tiers: list<AppTier>, isAll: bool, explicitTier: ?AppTier}
     */
    public static function resolveTargetTiers(array $argv, bool $defaultAll = false): array
    {
        [$tierArg, $runAll] = self::extractTierOption($argv);
        if ($tierArg !== null && $tierArg !== '' && !$runAll) {
            $resolved = AppTier::tryFromProfile($tierArg);
            if ($resolved === null) {
                $available = implode(', ', [...TierRegistry::names(), 'all']);
                throw new InvalidArgumentException(
                    sprintf("Unknown tier '%s'. Available: %s", $tierArg, $available)
                );
            }

            return ['tiers' => [$resolved], 'isAll' => false, 'explicitTier' => $resolved];
        }

        $isAll = $runAll || $defaultAll;
        $tiers = $isAll ? AppTier::cases() : [self::resolveConfiguredDefaultTier()];

        return ['tiers' => $tiers, 'isAll' => $isAll, 'explicitTier' => null];
    }

    /**
     * Scopes process environment variables (`AMMONLY_APP_PROFILE`, `TABLE_PREFIX`) to the active tier.
     */
    public static function scopeTierEnvironment(AppTier $tier, ?string $cronActorPrefix = null): void
    {
        $_ENV['AMMONLY_APP_PROFILE'] = $tier->value;
        $_SERVER['AMMONLY_APP_PROFILE'] = $tier->value;
        $_ENV['TABLE_PREFIX'] = $tier->prefix();
        $_SERVER['TABLE_PREFIX'] = $tier->prefix();
        putenv('AMMONLY_APP_PROFILE=' . $tier->value);
        putenv('TABLE_PREFIX=' . $tier->prefix());

        if ($cronActorPrefix !== null && $cronActorPrefix !== '') {
            $actor = $cronActorPrefix . $tier->value;
            $_ENV['AMMONLY_CRON_ACTOR'] = $actor;
            $_SERVER['AMMONLY_CRON_ACTOR'] = $actor;
            putenv('AMMONLY_CRON_ACTOR=' . $actor);
        }
    }

    /**
     * @param array<int, mixed> $argv
     * @return array{0: ?string, 1: bool}
     */
    private static function extractTierOption(array $argv): array
    {
        $tierArg = null;
        $runAll = false;
        $values = array_values($argv);

        foreach ($values as $idx => $raw) {
            $arg = trim((string) $raw);
            if ($arg === '--all' || $arg === '--tier=all') {
                $runAll = true;
            } elseif (str_starts_with($arg, '--tier=')) {
                $candidate = strtolower(trim(substr($arg, 7)));
                $runAll = $candidate === 'all';
                $tierArg = $runAll ? null : $candidate;
            } elseif (($arg === '--tier' || $arg === '-t') && isset($values[$idx + 1])) {
                $candidate = strtolower(trim((string) $values[$idx + 1]));
                $runAll = $candidate === 'all';
                $tierArg = $runAll ? null : $candidate;
            }
        }

        return [$tierArg, $runAll];
    }

    private static function resolveConfiguredDefaultTier(): AppTier
    {
        $dbConfig = InstallerConfigLoader::load();
        $dbParams = is_array($dbConfig['db'] ?? null) ? $dbConfig['db'] : [];

        return self::resolveTierFromDbConfig($dbParams);
    }

    /**
     * Resolves a tier from `db.table_prefix` / `db.prefix`, failing closed on unknown non-empty prefixes.
     *
     * @param array<string, mixed> $dbParams
     */
    public static function resolveTierFromDbConfig(
        array $dbParams,
        string $emptyFallbackPrefix = AppTier::PREFIX_PANEL
    ): AppTier {
        $rawPrefix = trim((string) ($dbParams['table_prefix'] ?? $dbParams['prefix'] ?? ''));
        $effective = $rawPrefix !== '' ? $rawPrefix : $emptyFallbackPrefix;
        $tier = AppTier::tryFromPrefix($effective);
        if ($tier === null) {
            throw new InvalidArgumentException(sprintf(
                "Unknown tier table prefix '%s' in the database configuration. Fix it or pass --tier=<slug>.",
                $effective
            ));
        }

        return $tier;
    }
}
