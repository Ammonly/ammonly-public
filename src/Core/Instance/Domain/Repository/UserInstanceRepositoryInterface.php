<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Instance\Domain\Model\UserInstance;

/**
 * User Instance Repository Interface Contract.
 *
 * @package App\Core\Instance\Domain\Repository
 */
interface UserInstanceRepositoryInterface
{
    /**
     * Finds a single active user instance by its ID.
     *
     * @param int $id Instance ID.
     * @return UserInstance|null Found instance or null.
     */
    public function findById(int $id): ?UserInstance;

    /**
     * Returns all active user instances for context selection.
     *
     * @return list<UserInstance> List of user instances.
     */
    public function findAllActive(): array;
}
