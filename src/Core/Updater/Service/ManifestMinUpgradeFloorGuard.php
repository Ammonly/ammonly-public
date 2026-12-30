<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlSchemaMaintenanceIntrospector;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Updater\Dto\UpdateManifestDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Infrastructure\Repository\SqlSystemVersionRepository;
use PDO;
use PDOException;

/**
 * Enforces the signed `min_upgrade_version` floor of the deployed `manifest.json` against the live database.
 *
 * Fails closed both when the active tier ledger records a version below `min_upgrade_version` and when no version
 * is recorded under the active tier prefix while the database holds a `*core_system_version` ledger belonging to
 * an unregistered schema layout. Empty databases and empty registered-tier ledgers pass as fresh installations.
 */
final readonly class ManifestMinUpgradeFloorGuard
{
    private const string LEDGER_SUFFIX = 'core_system_version';

    public function __construct(
        private PDO $pdo,
        private string $projectRoot,
        private string $profile = 'panel',
    ) {
    }

    /** @throws UpdaterException */
    public function assertSatisfied(?UpdateManifestDto $explicitManifest = null): void
    {
        $manifest = $explicitManifest ?? $this->readDeployedManifest();
        $minUpgrade = $manifest !== null ? self::normalize($manifest->minUpgradeVersion) : '';
        if ($manifest === null || $minUpgrade === '') {
            return;
        }

        $activePrefix = $this->resolveActiveTierPrefix();
        $installed = (new SqlSystemVersionRepository($this->pdo, $activePrefix))->findCurrentVersion();
        $normInstalled = self::normalize($installed);
        if ($normInstalled !== '') {
            if (version_compare($normInstalled, $minUpgrade, '<')) {
                throw new UpdaterException(sprintf(
                    'In-place upgrade from version %s to %s is not supported (minimum upgrade baseline is %s; '
                    . '0.0.x instances cannot be migrated). Perform a clean fresh installation of %s.',
                    (string) $installed,
                    $manifest->version,
                    $minUpgrade,
                    $manifest->version
                ));
            }

            return;
        }

        $foreignLedgers = $this->findForeignVersionLedgers();
        if ($foreignLedgers !== []) {
            throw new UpdaterException(sprintf(
                'In-place upgrade to %s is not supported: no installed version is recorded under table prefix "%s", '
                . 'but the database holds a version ledger of another schema layout (%s; minimum upgrade baseline '
                . 'is %s). Perform a clean fresh installation of %s.',
                $manifest->version,
                $activePrefix,
                implode(', ', $foreignLedgers),
                $minUpgrade,
                $manifest->version
            ));
        }
    }

    /**
     * Lists `*core_system_version` tables whose prefix belongs to no registered tier of `$this->projectRoot`.
     *
     * @return list<string>
     * @throws UpdaterException
     */
    public function findForeignVersionLedgers(): array
    {
        $known = [];
        foreach (TierRegistry::prefixes($this->projectRoot) as $prefix) {
            $known[strtolower($prefix . self::LEDGER_SUFFIX)] = true;
        }

        try {
            $rows = SqlSchemaMaintenanceIntrospector::listTables($this->pdo, 'BASE TABLE', null, true);
        } catch (PDOException $e) {
            throw new UpdaterException('Failed to inspect database version ledgers: ' . $e->getMessage(), 0, $e);
        }

        $foreign = [];
        foreach ($rows as $table) {
            $name = is_scalar($table) ? trim((string) $table) : '';
            $lower = strtolower($name);
            if ($lower !== '' && str_ends_with($lower, self::LEDGER_SUFFIX) && !isset($known[$lower])) {
                $foreign[] = $name;
            }
        }
        sort($foreign);

        return $foreign;
    }

    private function resolveActiveTierPrefix(): string
    {
        $descriptor = TierRegistry::descriptor($this->profile, $this->projectRoot)
            ?? TierRegistry::controlPlaneDescriptor($this->projectRoot);

        return $descriptor !== null ? $descriptor->prefix : AppTier::PREFIX_PANEL;
    }

    private function readDeployedManifest(): ?UpdateManifestDto
    {
        $manifestFile = rtrim($this->projectRoot, '/\\') . '/manifest.json';
        if (is_link($manifestFile) || !is_file($manifestFile) || !is_readable($manifestFile)) {
            return null;
        }
        $raw = (string) @file_get_contents($manifestFile);
        $data = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? UpdateManifestDto::fromArray($data) : null;
    }

    private static function normalize(?string $version): string
    {
        return ltrim(trim((string) $version), 'vV');
    }
}
