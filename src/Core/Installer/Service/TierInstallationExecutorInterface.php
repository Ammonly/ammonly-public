<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\TierInstallContext;
use App\Core\Installer\Dto\TierInstallDefinition;
use PDO;

/**
 * Interface contract for single-tier installation execution.
 *
 * @package App\Core\Installer\Service
 */
interface TierInstallationExecutorInterface
{
    /**
     * Executes end-to-end installation for a specific tier definition.
     *
     * @param int $tierIndex Zero-based execution index.
     * @param TierInstallDefinition $tierDef Target tier configuration.
     * @param TierInstallContext $context Runtime execution context.
     * @return PDO Active database connection.
     */
    public function installTier(
        int $tierIndex,
        TierInstallDefinition $tierDef,
        TierInstallContext $context
    ): PDO;
}
