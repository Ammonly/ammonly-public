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
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;

/**
 * Resolves and filters searchable fields for modules according to DB field/UIType metadata and CBAC.
 */
final readonly class SearchFieldResolver
{
    private const array STANDARD_SEARCHABLE_FIELD_KEYS = [
        'name',
        'label',
        'title',
        'first_name',
        'last_name',
        'company_name',
        'email',
        'secondary_email',
        'phone',
        'secondary_phone',
        'tax_identifier',
        'vat_id',
        'sku',
        'ean',
        'invoice_number',
        'invoice_no',
        'order_number',
        'order_no',
        'single_order_number',
        'quote_number',
        'quote_no',
        'contract_number',
        'contract_no',
        'ticket_number',
        'ticket_no',
        'username',
        'code',
        'subject',
        'domain',
        'domains',
    ];

    private const array SENSITIVE_KEY_FRAGMENTS = ['password', 'secret', 'token', 'api_key', 'hash'];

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
                if ($this->isFallbackSearchCandidate($f)) {
                    $searchable[] = $f;
                }
            }
        }

        return $this->filterPermittedFields($searchable, $module, $context);
    }

    private function isFallbackSearchCandidate(FieldMetadata $field): bool
    {
        $isStandardIdentifier = in_array($field->fieldKey, self::STANDARD_SEARCHABLE_FIELD_KEYS, true);
        if ($field->isSystem && !$isStandardIdentifier && $field->uitypeName !== 'autonumber') {
            return false;
        }
        $isCandidate = $field->isTitleField() || $field->uitypeName === 'tags' || $isStandardIdentifier;
        $isSearchableType = $isStandardIdentifier
            || $field->isSearchableType
            || UiTypeMetadataCatalog::isSearchableType($field->uitypeName);

        return $isCandidate && $isSearchableType;
    }

    private function isBlockedField(FieldMetadata $field): bool
    {
        $isAllowedSystemIdentifier = in_array($field->fieldKey, self::STANDARD_SEARCHABLE_FIELD_KEYS, true)
            || $field->uitypeName === 'autonumber';
        if (
            $field->isEncrypted()
            || str_starts_with($field->uitypeName, 'password')
            || ($field->isSystem && !$isAllowedSystemIdentifier)
        ) {
            return true;
        }
        $lowerKey = strtolower($field->fieldKey);
        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (str_contains($lowerKey, $fragment)) {
                return true;
            }
        }

        return false;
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
            if ($this->isBlockedField($field)) {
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
