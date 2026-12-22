<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\UpgradeTransitionInterface;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Security\ZipSecurityGuard;
use PDO;

/**
 * Discovers and executes ephemeral `v{A} -> v{B}` transition hooks from `extensions/release/transitions/*.php`.
 *
 * Keeps core `src/` 100% free of historical `Legacy*` migration classes. When no transition hotfix was staged
 * on the source release, discovery performs a single directory check with zero SQL queries.
 */
final class EphemeralUpgradeTransitionRunner
{
    public const string TRANSITIONS_REL_DIR = 'extensions/release/transitions';

    /** @var list<UpgradeTransitionInterface>|null */
    private ?array $loadedTransitions = null;

    public function __construct(
        private readonly string $projectRoot,
    ) {
    }

    public function runBeforeSchemaIndexes(PDO $pdo, SchemaDriverIntrospector $introspector, string $driver): int
    {
        $hooks = $this->loadTransitions();
        foreach ($hooks as $hook) {
            $hook->beforeSchemaIndexes($pdo, $introspector, $driver);
        }

        return count($hooks);
    }

    public function runAfterSchemaSync(PDO $pdo, SchemaDriverIntrospector $introspector, string $driver): int
    {
        $hooks = $this->loadTransitions();
        foreach ($hooks as $hook) {
            $hook->afterSchemaSync($pdo, $introspector, $driver);
        }

        return count($hooks);
    }

    /**
     * @return list<UpgradeTransitionInterface>
     */
    public function loadTransitions(): array
    {
        if ($this->loadedTransitions !== null) {
            return $this->loadedTransitions;
        }

        $files = $this->discoverSafeTransitionFiles();
        $instances = [];
        foreach ($files as $absPath => $relPath) {
            $loaded = (static fn(string $file): mixed => require $file)($absPath);
            if (!$loaded instanceof UpgradeTransitionInterface) {
                throw new UpdaterException(sprintf(
                    'Ephemeral upgrade transition "%s" must return an UpgradeTransitionInterface instance.',
                    $relPath
                ));
            }
            $instances[] = $loaded;
        }

        $this->loadedTransitions = $instances;

        return $instances;
    }

    /**
     * @return array<string, string> Map of validated absolute file path => normalized relative path.
     */
    private function discoverSafeTransitionFiles(): array
    {
        $realTransDir = $this->resolveVerifiedTransitionsDir();
        if ($realTransDir === null) {
            return [];
        }

        $entries = scandir($realTransDir) ?: [];
        sort($entries);
        $safeFiles = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $relPath = self::TRANSITIONS_REL_DIR . '/' . $entry;
            $realFile = $this->validateSingleTransitionEntry($realTransDir, $entry, $relPath);
            if ($realFile !== null) {
                $safeFiles[$realFile] = $relPath;
            }
        }

        return $safeFiles;
    }

    private function resolveVerifiedTransitionsDir(): ?string
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $relDir = $root . '/extensions/release';
        $transDir = $root . '/' . self::TRANSITIONS_REL_DIR;
        $dirsExist = $root !== '' && !is_link($root) && is_dir($root)
            && !is_link($relDir) && !is_link($transDir) && is_dir($transDir);
        $realRoot = $dirsExist ? realpath($root) : false;
        $realTransDir = $dirsExist ? realpath($transDir) : false;

        return ($realRoot !== false && $realTransDir !== false && $this->isInsideRoot($realTransDir, $realRoot))
            ? $realTransDir
            : null;
    }

    private function validateSingleTransitionEntry(string $realTransDir, string $entry, string $relPath): ?string
    {
        $candidate = $realTransDir . DIRECTORY_SEPARATOR . $entry;
        if (!ZipSecurityGuard::isEphemeralHotfixTransitionPath($relPath) || is_link($candidate)) {
            throw new UpdaterException(sprintf(
                'Unsafe or invalid file detected in ephemeral transitions directory: %s',
                $relPath
            ));
        }
        $realFile = realpath($candidate);

        return ($realFile !== false && is_file($realFile) && $this->isInsideRoot($realFile, $realTransDir))
            ? $realFile
            : null;
    }

    private function isInsideRoot(string $candidateReal, string $baseReal): bool
    {
        $normCand = str_replace('\\', '/', $candidateReal);
        $normBase = rtrim(str_replace('\\', '/', $baseReal), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $normCand = strtolower($normCand);
            $normBase = strtolower($normBase);
        }

        return str_starts_with($normCand, $normBase . '/');
    }
}
