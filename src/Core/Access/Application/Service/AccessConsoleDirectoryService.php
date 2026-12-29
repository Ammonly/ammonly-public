<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use Exception;

/**
 * Application service supplying the Access Management console with structure nodes and tier-scoped users.
 *
 * Users are always resolved for the requested tier only; a non-Panel failure never falls back to Panel users.
 */
final readonly class AccessConsoleDirectoryService
{
    private const int USER_LIST_LIMIT = 1000;

    public function __construct(
        private StructureRepositoryInterface $structureRepo,
        private UserRepositoryInterface $userRepo,
    ) {
    }

    /**
     * @return array<int, StructureNode>
     */
    public function getActiveStructures(): array
    {
        return $this->structureRepo->findAllActive();
    }

    /**
     * Resolves tier-scoped users list without ever falling back to Panel users on non-Panel failure.
     *
     * @return list<array<string, mixed>>
     */
    public function getUsersForScope(string $scope): array
    {
        $tier = AppTier::fromProfile($scope);
        if (!$tier->isControlPlane()) {
            return $this->resolveNonPanelUsers($tier);
        }

        return array_values($this->userRepo->searchAutocomplete('', self::USER_LIST_LIMIT));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resolveNonPanelUsers(AppTier $tier): array
    {
        if (!method_exists($this->userRepo, 'forPrefix')) {
            return [];
        }

        try {
            return array_values(
                $this->userRepo->forPrefix($tier->prefix())->searchAutocomplete('', self::USER_LIST_LIMIT)
            );
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }
}
