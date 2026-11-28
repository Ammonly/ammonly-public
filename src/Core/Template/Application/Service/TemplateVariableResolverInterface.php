<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for resolving template variables and metadata catalogs.
 *
 * @package App\Core\Template\Application\Service
 */
interface TemplateVariableResolverInterface
{
    /**
     * Resolves complete template context variables for a specific record.
     *
     * @param string                    $moduleName      Target module name.
     * @param int|null                  $recordId        Optional primary record identifier.
     * @param array<string, mixed>      $overrides       Explicit variable overrides.
     * @param array<string, mixed>|null $user            Optional current user identity data.
     * @param PermissionContext|null    $context         Optional actor permission context.
     * @param PermissionGuard|null      $permissionGuard Optional permission guard.
     * @return array<string, mixed> Hierarchical context dictionary for Twig rendering.
     */
    public function resolveContext(
        string $moduleName,
        ?int $recordId = null,
        array $overrides = [],
        ?array $user = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array;

    /**
     * Resolves template context variables for a collection of records (list scope).
     *
     * @param string                    $moduleName      Target module name.
     * @param array<int>                $recordIds       Optional explicit list of record IDs.
     * @param array<string, mixed>|null $user            Optional current user identity data.
     * @param PermissionContext|null    $context         Optional actor permission context.
     * @param PermissionGuard|null      $permissionGuard Optional permission guard.
     * @return array<string, mixed> Hierarchical context dictionary for Twig rendering.
     */
    public function resolveListContext(
        string $moduleName,
        array $recordIds = [],
        ?array $user = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array;

    /**
     * Returns categorized catalog of available variables for the visual Variable Picker UI.
     *
     * @param string                 $moduleName      Target module machine name.
     * @param PermissionContext|null $context         Optional actor permission context.
     * @param PermissionGuard|null   $permissionGuard Optional permission guard.
     * @return array<string, mixed> Categorized variable tree.
     */
    public function getAvailableVariables(
        string $moduleName,
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array;
}
