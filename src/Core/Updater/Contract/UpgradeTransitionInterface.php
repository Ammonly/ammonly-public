<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Service\SchemaDriverIntrospector;
use PDO;

/**
 * Contract for ephemeral `v{A} -> v{B}` upgrade transition hooks delivered via source-release hotfixes.
 *
 * Implementations live exclusively outside `src/` inside `extensions/release/transitions/*.php`, execute once
 * during `PostUpdateFinalizerService::finalize()`, and are purged to zero files by `ReleaseOverlayCleanupService`
 * immediately after finalization succeeds.
 */
interface UpgradeTransitionInterface
{
    /**
     * Executes data/column preparation after new columns are added and before unique indexes/constraints apply.
     */
    public function beforeSchemaIndexes(PDO $pdo, SchemaDriverIntrospector $introspector, string $driver): void;

    /**
     * Executes post-DDL data/catalog cleanup after canonical declarative schema synchronization completes.
     */
    public function afterSchemaSync(PDO $pdo, SchemaDriverIntrospector $introspector, string $driver): void;
}
