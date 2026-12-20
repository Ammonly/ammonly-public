<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;

/**
 * Executes post-update schema, metadata catalog, and multi-tier table synchronization inside an
 * isolated PHP CLI subprocess so newly extracted release classes never collide with pre-loaded
 * classes from the previous release (`v0.0.1`..`v0.0.3` and future `v{A} -> v{B}` upgrades).
 */
final class LegacyInMemoryFinalizerBridge
{
    public const string ENV_FINALIZE_ROOT = 'AMMONLY_FINALIZE_ROOT';

    public static function syncIfInvokedFromLegacyFinalizer(string $projectRoot, string $profile): void
    {
        if (!self::shouldRunLegacyBridge($projectRoot)) {
            return;
        }
        [$dbAdminUser, $dbAdminPass] = self::resolveParentCliDbCredentials();
        self::runSubprocess($projectRoot, $profile, false, $dbAdminUser, $dbAdminPass);
    }

    /**
     * @return array{
     *     schema_applied: int,
     *     schema_failed: int,
     *     metadata_synced: bool,
     *     tiers_synced: bool,
     *     assets_published: int,
     *     gateway_config_updated: bool,
     *     compose_stack_updated: bool
     * }
     */
    public static function runSubprocess(
        string $projectRoot,
        string $profile,
        bool $publishModuleAssets,
        ?string $dbAdminUser = null,
        ?string $dbAdminPass = null,
    ): array {
        $inlinePhp = <<<'PHP'
define('AMMONLY_APP', true);
try {
    $root = getenv('AMMONLY_FINALIZE_ROOT') ?: getcwd();
    require $root . '/vendor/autoload.php';
    \App\Core\Bootstrap\Configurator\ModularAutoloadRepairer::repair($root);
    $u = getenv('AMMONLY_FINALIZE_DB_USER') ?: null;
    $p = getenv('AMMONLY_FINALIZE_DB_PASS') ?: null;
    $pdo = \App\Core\Database\FallbackPdoResolver::resolveSchemaAdminConnection(null, $u, $p)
        ?? \App\Core\Database\FallbackPdoResolver::resolveDefaultConnection();
    $f = new \App\Core\Updater\Service\PostUpdateFinalizerService(
        $root,
        $pdo,
        null,
        null,
        getenv('AMMONLY_FINALIZE_ASSETS') === '1',
        getenv('AMMONLY_FINALIZE_PROFILE') ?: 'panel'
    );
    echo "\nAMMONLY_FINALIZE_JSON:" . json_encode($f->finalize(), JSON_THROW_ON_ERROR) . "\n";
} catch (\Exception | \Error $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . "\n");
    exit(1);
}
PHP;
        $env = array_merge($_ENV, getenv() ?: [], [
            self::ENV_FINALIZE_ROOT    => $projectRoot,
            'AMMONLY_FINALIZE_PROFILE' => $profile !== '' ? $profile : 'panel',
            'AMMONLY_FINALIZE_ASSETS'  => $publishModuleAssets ? '1' : '0',
            'AMMONLY_FINALIZE_DB_USER' => $dbAdminUser ?? '',
            'AMMONLY_FINALIZE_DB_PASS' => $dbAdminPass ?? '',
        ]);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $cmd = [
            PHP_BINARY, '-d', 'pcov.enabled=0', '-d', 'opcache.enable_cli=0', '-d', 'memory_limit=512M', '-r',
            $inlinePhp,
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $projectRoot, $env);
        if (!is_resource($proc)) {
            throw new UpdaterException('Failed to spawn isolated post-update finalizer subprocess.');
        }
        fclose($pipes[0]);
        [$stdout, $stderr] = self::drainProcessPipesWithTimeout($proc, $pipes[1], $pipes[2], 300);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
        $markerPos = strrpos($stdout, 'AMMONLY_FINALIZE_JSON:');
        if ($exitCode !== 0 || $markerPos === false) {
            $combinedDiag = trim($stdout . ($stderr !== '' ? "\n" . $stderr : ''));
            throw new UpdaterException(
                'Isolated post-update finalizer failed: ' . trim(substr($combinedDiag, 0, 1500))
            );
        }
        $afterMarker = substr($stdout, $markerPos + 22);
        $jsonLine = strtok($afterMarker, "\r\n");
        /** @var mixed $decoded */
        $decoded = is_string($jsonLine) ? json_decode(trim($jsonLine), true) : null;
        if (!is_array($decoded)) {
            throw new UpdaterException('Invalid JSON returned by post-update finalizer subprocess.');
        }

        return [
            'schema_applied'         => (int) ($decoded['schema_applied'] ?? 0),
            'schema_failed'          => (int) ($decoded['schema_failed'] ?? 0),
            'metadata_synced'        => (bool) ($decoded['metadata_synced'] ?? false),
            'tiers_synced'           => (bool) ($decoded['tiers_synced'] ?? false),
            'assets_published'       => (int) ($decoded['assets_published'] ?? 0),
            'gateway_config_updated' => (bool) ($decoded['gateway_config_updated'] ?? false),
            'compose_stack_updated'  => (bool) ($decoded['compose_stack_updated'] ?? false),
        ];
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
            if (
                ($frame['class'] ?? '') === PostUpdateFinalizerService::class
                && $frame['function'] === 'finalize'
            ) {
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

    /**
     * Reads stdout and stderr concurrently with `stream_select()` to prevent 64 KiB pipe deadlocks
     * and enforces a hard wall-clock timeout with `proc_terminate()`.
     *
     * @param resource $proc
     * @param resource $stdoutPipe
     * @param resource $stderrPipe
     * @return array{0: string, 1: string}
     */
    private static function drainProcessPipesWithTimeout($proc, $stdoutPipe, $stderrPipe, int $timeoutSeconds): array
    {
        stream_set_blocking($stdoutPipe, false);
        stream_set_blocking($stderrPipe, false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + max(5, $timeoutSeconds);
        $open = [1 => $stdoutPipe, 2 => $stderrPipe];

        while ($open !== []) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                @proc_terminate($proc);
                throw new UpdaterException(
                    sprintf('Isolated post-update finalizer timed out after %d seconds.', $timeoutSeconds)
                );
            }
            $read = array_values($open);
            $write = null;
            $except = null;
            $sec = (int) floor($remaining);
            $usec = (int) (($remaining - $sec) * 1_000_000);
            $ready = @stream_select($read, $write, $except, $sec, $usec);
            if ($ready === false || $ready === 0) {
                continue;
            }
            foreach ($read as $stream) {
                self::consumePipeChunk($stream, $stdoutPipe, $open, $stdout, $stderr);
            }
        }

        return [$stdout, $stderr];
    }

    /**
     * @param resource $stream
     * @param resource $stdoutPipe
     * @param array<int, resource> $open
     */
    private static function consumePipeChunk(
        $stream,
        $stdoutPipe,
        array &$open,
        string &$stdout,
        string &$stderr,
    ): void {
        $chunk = fread($stream, 65536);
        $text = is_string($chunk) ? $chunk : '';
        $isOut = $stream === $stdoutPipe;
        if ($isOut) {
            $stdout .= $text;
        } else {
            $stderr .= $text;
        }
        if ($chunk === '' && feof($stream)) {
            unset($open[$isOut ? 1 : 2]);
        }
    }
}
