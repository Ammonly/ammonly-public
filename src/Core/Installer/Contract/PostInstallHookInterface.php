<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;

/**
 * Contract for tier-specific post-installation tasks.
 *
 * @package App\Core\Installer\Contract
 */
interface PostInstallHookInterface
{
    /**
     * Executes post-installation task for given tier context.
     *
     * @param PDO                  $pdo        Active database connection.
     * @param string               $prefix     Tier database table prefix.
     * @param array<string, mixed> $tierConfig Tier installation configuration array.
     * @param array<string, mixed> $options    CLI options and installation parameters.
     */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void;
}
