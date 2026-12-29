<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Model\User;

/**
 * Resolves target user record metadata across tiers for password mutation authorization and policy guards.
 */
interface UserPasswordTargetInspectorInterface
{
    /**
     * @return array{
     *     id: int,
     *     username: string,
     *     allows_local_password: bool,
     *     owner: int,
     *     special_access: int,
     *     entity: User
     * }|null
     */
    public function inspectTarget(AppTier $tier, int $id): ?array;

    /**
     * Resolves dynamic Have I Been Pwned integration metadata without hardcoded record IDs.
     *
     * @return array{id: int|null, name: string, url: string}
     */
    public function resolveHibpIntegrationMetadata(): array;
}
