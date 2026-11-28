<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;

/**
 * Module Builder Service Contract.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
interface ModuleBuilderServiceInterface
{
    /**
     * Creates a new module with physical SQL table, sections, fields, filters, and relations.
     *
     * @param ModuleDefinitionDto     $definition
     * @param PermissionContext|null $context
     * @return int Newly created module ID.
     */
    public function createModule(ModuleDefinitionDto $definition, ?PermissionContext $context = null): int;

    /**
     * Updates an existing module and applies delta alterations to physical table.
     *
     * @param int                     $moduleId
     * @param ModuleDefinitionDto     $definition
     * @param PermissionContext|null $context
     */
    public function updateModule(
        int $moduleId,
        ModuleDefinitionDto $definition,
        ?PermissionContext $context = null,
    ): void;

    /**
     * Loads full composite module definition for the wizard in edit mode.
     *
     * @param int                     $moduleId
     * @param PermissionContext|null $context
     * @return ModuleDefinitionDto
     */
    public function getModuleDefinition(int $moduleId, ?PermissionContext $context = null): ModuleDefinitionDto;

    /**
     * Deletes an existing module along with all metadata and optional physical table.
     *
     * @param int                     $moduleId  Target module ID.
     * @param bool                    $dropTable Whether to drop physical SQL table (default true).
     * @param PermissionContext|null $context   Permission context.
     */
    public function deleteModule(
        int $moduleId,
        bool $dropTable = true,
        ?PermissionContext $context = null,
    ): void;

    /**
     * Returns dictionary metadata for wizard dropdowns (UiTypes, picklists, target modules).
     *
     * @param PermissionContext|null $context
     * @return array<string, mixed>
     */
    public function getBuilderMetadata(?PermissionContext $context = null): array;
}

