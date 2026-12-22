<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;

/**
 * Executes post-update schema, metadata catalog, and multi-tier table synchronization inside an
 * isolated PHP CLI subprocess so newly extracted release classes never collide with pre-loaded
 * classes from the previous release (`v{A} -> v{B}` upgrades).
 */
final class SubprocessFinalizerBridge
{
    public const string ENV_FINALIZE_ROOT = 'AMMONLY_FINALIZE_ROOT';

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

        $rawPreserved = is_array($decoded['preserved_retired_tables'] ?? null)
            ? $decoded['preserved_retired_tables']
            : [];
        $preservedTables = array_values(array_filter(
            array_map(static fn(mixed $item): string => is_string($item) ? trim($item) : '', $rawPreserved),
            static fn(string $table): bool => $table !== ''
        ));

        return [
            'schema_applied'           => (int) ($decoded['schema_applied'] ?? 0),
            'schema_failed'            => (int) ($decoded['schema_failed'] ?? 0),
            'metadata_synced'          => (bool) ($decoded['metadata_synced'] ?? false),
            'tiers_synced'             => (bool) ($decoded['tiers_synced'] ?? false),
            'assets_published'         => (int) ($decoded['assets_published'] ?? 0),
            'gateway_config_updated'   => (bool) ($decoded['gateway_config_updated'] ?? false),
            'compose_stack_updated'    => (bool) ($decoded['compose_stack_updated'] ?? false),
            'preserved_retired_tables' => $preservedTables,
        ];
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
