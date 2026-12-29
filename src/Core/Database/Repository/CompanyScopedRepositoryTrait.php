<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;

/**
 * Trait providing instance-aware PDO connection resolution for SQL repositories.
 *
 * Expects the composing repository class to hold `$pdo`, optional `$instanceManager`,
 * and optional `$userPdo` properties.
 */
trait CompanyScopedRepositoryTrait
{
    /**
     * Resolves the active PDO connection depending on the current instance context.
     *
     * @return PDO Secondary instance PDO when in remote context, primary PDO otherwise.
     */
    private function getPdo(): PDO
    {
        if (
            isset($this->instanceManager)
            && $this->instanceManager->isRemote()
            && isset($this->userPdo)
        ) {
            return $this->userPdo;
        }

        return $this->pdo;
    }
}
