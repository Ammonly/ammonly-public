<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Domain\Repository\UserInstanceRepositoryInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Instance Context Manager Service.
 *
 * Manages active instance context switching between local admin console
 * and connected remote user SaaS application instances.
 *
 * @package App\Core\Instance\Application\Service
 */
final readonly class InstanceContextManager implements InstanceContextManagerInterface
{
    public const string SESSION_KEY = 'active_user_instance_id';

    /**
     * InstanceContextManager constructor.
     *
     * @param UserInstanceRepositoryInterface $instanceRepo Instance repository.
     * @param SessionInterface $session Active user session.
     */
    public function __construct(
        private UserInstanceRepositoryInterface $instanceRepo,
        private SessionInterface $session
    ) {
    }

    /**
     * Returns currently active instance ID (or null for local admin console).
     *
     * @return int|null Instance ID or null if local.
     */
    public function getActiveInstanceId(): ?int
    {
        $val = $this->session->get(self::SESSION_KEY);
        if ($val === null || (int) $val <= 0) {
            return null;
        }

        return (int) $val;
    }

    /**
     * Returns active UserInstance domain model or null if local.
     *
     * @return UserInstance|null Active instance or null.
     */
    public function getActiveInstance(): ?UserInstance
    {
        $id = $this->getActiveInstanceId();
        if ($id === null) {
            return null;
        }

        $instance = $this->instanceRepo->findById($id);
        if ($instance === null || !$instance->isActive) {
            $this->switchToLocal();
            return null;
        }

        return $instance;
    }

    /**
     * Checks if current execution context is connected to a remote user instance.
     *
     * @return bool True if remote instance is active.
     */
    public function isRemote(): bool
    {
        return $this->getActiveInstanceId() !== null;
    }

    /**
     * Switches context to local admin console.
     */
    public function switchToLocal(): void
    {
        $this->session->remove(self::SESSION_KEY);
    }

    /**
     * Switches context to specified remote user instance.
     *
     * @param int $instanceId Target instance ID.
     * @return bool True if switch succeeded, false if instance not found/inactive.
     */
    public function switchToInstance(int $instanceId): bool
    {
        if ($instanceId <= 0) {
            $this->switchToLocal();
            return true;
        }

        $instance = $this->instanceRepo->findById($instanceId);
        if ($instance === null || !$instance->isActive) {
            return false;
        }

        $this->session->set(self::SESSION_KEY, $instance->id);
        return true;
    }

    /**
     * Returns all available active instances for context selection dropdown.
     *
     * @return list<UserInstance> List of active instances.
     */
    public function getAllActiveInstances(): array
    {
        return $this->instanceRepo->findAllActive();
    }
}
