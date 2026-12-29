<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative per-operation and per-action MFA step-up contract for permission profiles.
 *
 * @package App\Modules\Panel\Identity\Profiles\Domain\Repository
 */
interface ProfileMfaPermissionRepositoryInterface
{
    public function setModuleMfaPermissions(
        int $profileId,
        string $moduleName,
        bool $mfaCreate,
        bool $mfaEdit,
        bool $mfaDelete,
    ): void;

    public function setActionMfaPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $requireMfa,
    ): void;

    /**
     * @return array<string, bool> Map keyed by `"module.action"` or `"global.action"`.
     */
    public function getActionMfaRequirements(int $profileId): array;

    public function requiresMfaForModuleOperation(int $profileId, string $moduleName, string $operation): bool;

    public function requiresMfaForAction(int $profileId, string $actionName, ?string $moduleName = null): bool;
}
