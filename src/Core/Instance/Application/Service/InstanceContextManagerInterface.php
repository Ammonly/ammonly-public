<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Instance\Domain\Model\UserInstance;

/**
 * Instance Context Manager Interface.
 *
 * @package App\Core\Instance\Application\Service
 */
interface InstanceContextManagerInterface
{
    /**
     * Returns currently active instance ID (or null for local admin console).
     *
     * @return int|null Instance ID or null if local.
     */
    public function getActiveInstanceId(): ?int;

    /**
     * Returns active UserInstance domain model or null if local.
     *
     * @return UserInstance|null Active instance or null.
     */
    public function getActiveInstance(): ?UserInstance;

    /**
     * Checks if current execution context is connected to a remote user instance.
     *
     * @return bool True if remote instance is active.
     */
    public function isRemote(): bool;

    /**
     * Switches context to local admin console.
     */
    public function switchToLocal(): void;

    /**
     * Switches context to specified remote user instance.
     *
     * @param int $instanceId Target instance ID.
     * @return bool True if switch succeeded, false if instance not found/inactive.
     */
    public function switchToInstance(int $instanceId): bool;

    /**
     * Returns all available active instances for context selection dropdown.
     *
     * @return list<UserInstance> List of active instances.
     */
    public function getAllActiveInstances(): array;
}
