<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Support\BootstrapSyncCatalogDefaults;

/**
 * Resolves metadata manifests and declarative `tier.module.field > tier.module.field`
 * specifications for built-in Cross-Tier Workflow Synchronization Scripts.
 */
final class BuiltInSyncScriptManifestCatalog
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function getAll(?DeclarativeSyncCatalogReaderInterface $catalogReader = null): array
    {
        $reader = $catalogReader ?? new BootstrapSyncCatalogDefaults();

        return $reader->readBuiltInScriptManifests();
    }
}
