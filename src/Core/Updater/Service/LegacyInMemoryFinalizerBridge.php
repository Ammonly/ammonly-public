<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Permanent cross-release CLI parent-process autoload ABI shim delegating to `SubprocessFinalizerBridge`.
 *
 * Shipped `0.0.4`..`0.0.19` installations hold `PostUpdateFinalizerService` in memory during single-process
 * CLI upgrades (`bin/install --package=...` and `bin/yii system:update ...`) and autoload this class from disk
 * AFTER `FileOperationsService::applyChanges()` replaces `src/`. Keeping this class on disk ensures every
 * `0.0.x -> 0.0.20+` upgrade cleanly spawns the isolated finalizer subprocess without requiring a prior hotfix.
 */
final class LegacyInMemoryFinalizerBridge
{
    public const string ENV_FINALIZE_ROOT = SubprocessFinalizerBridge::ENV_FINALIZE_ROOT;

    public static function syncIfInvokedFromLegacyFinalizer(string $projectRoot, string $profile): void
    {
        if (!self::shouldRunLegacyBridge($projectRoot)) {
            return;
        }
        [$dbAdminUser, $dbAdminPass] = self::resolveParentCliDbCredentials();
        SubprocessFinalizerBridge::runSubprocess($projectRoot, $profile, false, $dbAdminUser, $dbAdminPass);
    }

    /**
     * @return array{
     *     schema_applied: int,
     *     schema_failed: int,
     *     metadata_synced: bool,
     *     tiers_synced: bool,
     *     assets_published: int,
     *     gateway_config_updated: bool,
     *     compose_stack_updated: bool,
     *     preserved_retired_tables: list<string>
     * }
     */
    public static function runSubprocess(
        string $projectRoot,
        string $profile,
        bool $publishModuleAssets,
        ?string $dbAdminUser = null,
        ?string $dbAdminPass = null,
    ): array {
        return SubprocessFinalizerBridge::runSubprocess(
            $projectRoot,
            $profile,
            $publishModuleAssets,
            $dbAdminUser,
            $dbAdminPass
        );
    }

    private static function shouldRunLegacyBridge(string $projectRoot): bool
    {
        if (
            PHP_SAPI !== 'cli'
            || defined('PHPUNIT_COMPOSER_INSTALL')
            || getenv(self::ENV_FINALIZE_ROOT) !== false
            || !is_file($projectRoot . '/vendor/autoload.php')
            || !is_file($projectRoot . '/config/settings/database.php')
        ) {
            return false;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $frame) {
            if (($frame['class'] ?? '') === PostUpdateFinalizerService::class && $frame['function'] === 'finalize') {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function resolveParentCliDbCredentials(): array
    {
        $argv = isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : [];
        $rawUser = self::extractCliOptionValue($argv, '--db-admin-user');
        $cliPass = self::extractCliOptionValue($argv, '--db-admin-pass');
        $pass = self::readEnvNonEmpty('AMMONLY_DB_ADMIN_PASS') ?? $cliPass;
        $user = $rawUser !== null ? trim($rawUser) : '';
        if ($user === '' && $pass !== null) {
            $user = 'usr_schema_admin';
        }

        return [$user !== '' ? $user : null, $pass];
    }

    /** @param array<int|string, mixed> $argv */
    private static function extractCliOptionValue(array $argv, string $flag): ?string
    {
        $values = array_values($argv);
        $prefix = $flag . '=';
        $resolved = null;
        foreach ($values as $idx => $rawArg) {
            $arg = (string) $rawArg;
            if (str_starts_with($arg, $prefix)) {
                $candidate = substr($arg, strlen($prefix));
                $resolved = $candidate !== '' ? $candidate : null;
            } elseif ($arg === $flag && isset($values[$idx + 1])) {
                $candidate = (string) $values[$idx + 1];
                $resolved = $candidate !== '' ? $candidate : null;
            }
        }

        return $resolved;
    }

    private static function readEnvNonEmpty(string $key): ?string
    {
        foreach ([$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key) ?: null] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }
}
