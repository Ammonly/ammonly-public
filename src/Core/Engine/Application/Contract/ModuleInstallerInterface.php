<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Installer\ModuleManifest;
use PDO;

/**
 * Application contract for declarative, idempotent installation and uninstallation of domain modules.
 *
 * @package App\Core\Engine\Application\Contract
 */
interface ModuleInstallerInterface
{
    /**
     * Installs or updates a domain module from declarative manifest into database.
     *
     * @param PDO            $pdo      Active PDO database connection instance.
     * @param ModuleManifest $manifest Declarative module manifest DTO.
     * @return int Installed or updated module integer ID.
     */
    public function install(PDO $pdo, ModuleManifest $manifest): int;

    /**
     * Uninstalls domain module and its metadata cascade.
     *
     * @param PDO    $pdo        Active PDO database connection instance.
     * @param string $moduleName Programmatic module name to uninstall.
     * @return bool True if uninstalled successfully.
     */
    public function uninstall(PDO $pdo, string $moduleName): bool;
}
