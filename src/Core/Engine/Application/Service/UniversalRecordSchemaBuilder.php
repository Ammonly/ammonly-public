<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;

/**
 * Universal Record Schema Builder.
 *
 * Builds field schemas for modules respecting profile permissions.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class UniversalRecordSchemaBuilder
{
    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PermissionGuard $guard,
    ) {
    }

    /**
     * Builds module field schema list for UI and API clients.
     *
     * @return array<int, array<string, mixed>>
     */
    public function buildSchema(string $moduleName, PermissionContext $context): array
    {
        $module = $this->metadata->findModule($moduleName);
        $this->guard->assertReadAccess($module, $context);

        $fields = $this->metadata->findFields($module->id);
        $schema = [];

        foreach ($fields as $field) {
            if ($field->isSystem) {
                continue;
            }

            $isReadonly = $field->isReadonly;
            if (!$this->guard->canField($context, $moduleName, $field->fieldKey, 'read')) {
                continue;
            }
            if (!$this->guard->canField($context, $moduleName, $field->fieldKey, 'write')) {
                $isReadonly = true;
            }

            $schema[] = [
                'key'             => $field->fieldKey,
                'label'           => $field->label,
                'uitype'          => $field->uitypeName,
                'is_mandatory'    => $field->isMandatory,
                'is_readonly'     => $isReadonly,
                'is_sortable'     => $field->isSortable,
                'is_filterable'   => $field->isFilterable,
                'is_link'         => $field->isLink(),
                'is_title'        => $field->isTitleField(),
                'icon_class'      => $field->getIconClass(),
                'relation_module' => $field->relationModule,
                'options'         => $field->filterOptions,
                'placeholder'     => $field->placeholder,
                'default'         => $field->defaultValue,
            ];
        }

        return $schema;
    }
}
