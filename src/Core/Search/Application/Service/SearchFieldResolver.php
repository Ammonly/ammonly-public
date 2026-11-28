<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;

/**
 * Resolves and filters searchable fields for modules according to DB field/UIType metadata and CBAC.
 */
final readonly class SearchFieldResolver
{
    private ?PermissionGuard $guard;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepo,
        ?ProfilePermissionRepositoryInterface $profileRepo = null,
        ?PermissionGuard $guard = null
    ) {
        $this->guard = $guard ?? ($profileRepo !== null ? new PermissionGuard(profileRepo: $profileRepo) : null);
    }

    /**
     * @return list<FieldMetadata>
     */
    public function resolveSearchableFields(
        ModuleMetadata $module,
        PermissionContext $context
    ): array {
        $searchable = $this->metadataRepo->findGlobalSearchFields($module->id);
        if ($searchable === []) {
            foreach ($this->metadataRepo->findFields($module->id) as $f) {
                $isCandidate = $f->isTitleField() || $f->uitypeName === 'tags';
                $isSearchableType = $f->isSearchableType || UiTypeMetadataCatalog::isSearchableType($f->uitypeName);
                if (!$f->isSystem && $isCandidate && $isSearchableType) {
                    $searchable[] = $f;
                }
            }
        }

        return $this->filterPermittedFields($searchable, $module, $context);
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return list<FieldMetadata>
     */
    private function filterPermittedFields(
        array $fields,
        ModuleMetadata $module,
        PermissionContext $context
    ): array {
        if ($this->guard === null || !$context->isAuthenticated()) {
            return [];
        }

        $filtered = [];
        foreach ($fields as $field) {
            if ($field->isSystem || $field->isEncrypted() || str_starts_with($field->uitypeName, 'password')) {
                continue;
            }
            if (!$this->guard->canField($context, $module->name, $field->fieldKey, 'read')) {
                continue;
            }
            $filtered[] = $field;
        }

        return $filtered;
    }
}
