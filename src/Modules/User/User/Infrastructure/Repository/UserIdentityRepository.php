<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Application\Identity\UserIdentity;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use Yiisoft\Auth\IdentityInterface;
use Yiisoft\Auth\IdentityRepositoryInterface;

/**
 * User Identity Repository.
 *
 * Provides identity resolution for Yii3 User component via UserRepositoryInterface.
 *
 * @package App\Modules\User\Infrastructure\Repository
 */
final readonly class UserIdentityRepository implements IdentityRepositoryInterface
{
    /**
     * UserIdentityRepository constructor.
     *
     * @param UserRepositoryInterface $userRepository Underlying user repository contract.
     */
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {
    }

    /**
     * Finds identity by its identifier.
     *
     * @param string $id Identity identifier (user ID).
     *
     * @return IdentityInterface|null Identity instance or null if not found.
     */
    public function findIdentity(string $id): ?IdentityInterface
    {
        $user = $this->userRepository->findById((int) $id);

        return $user !== null ? new UserIdentity($user->getId(), $user->getLocale()) : null;
    }
}
