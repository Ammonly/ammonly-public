<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Service\FieldDefinitionUiTypeValidatorInterface;
use App\Core\Engine\Domain\Service\PhysicalFieldColumnSynchronizerInterface;
use App\Core\Search\Application\Service\SearchIndexOptimizer;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;

/**
 * Handles validation, metadata enrichment, and physical column synchronization for system_fields lifecycle.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class SystemFieldsLifecycleHandler
{
    /**
     * SystemFieldsLifecycleHandler constructor.
     *
     * @param FieldDefinitionUiTypeValidatorInterface $uiTypeValidator Field UiType validator and enricher.
     * @param PhysicalFieldColumnSynchronizerInterface $columnSynchronizer Physical column DDL synchronizer.
     * @param MetadataRepositoryInterface $metadata Metadata repository.
     * @param SearchIndexOptimizer|null $indexOptimizer Optional global search index optimizer.
     */
    public function __construct(
        private FieldDefinitionUiTypeValidatorInterface $uiTypeValidator,
        private PhysicalFieldColumnSynchronizerInterface $columnSynchronizer,
        private MetadataRepositoryInterface $metadata,
        private ?SearchIndexOptimizer $indexOptimizer = null
    ) {
    }

    /**
     * Validates and enriches field payload during create lifecycle.
     *
     * @param array<string, mixed> $data Field data payload modified in-place.
     * @param array<string, mixed> $input Raw input data.
     * @param PermissionContext|null $context Actor security context.
     * @throws ValidationException When UiType validation fails.
     */
    public function prepareCreate(array &$data, array $input, ?PermissionContext $context = null): void
    {
        $error = $this->uiTypeValidator->validateAndEnrich($data, $input, $context);
        if ($error !== null) {
            throw new ValidationException(['uitype_id' => $error]);
        }

        $this->enrichValidationRules($data, $input);
        $this->enrichColumnExpression($data);

        $data['is_sortable'] = $data['is_sortable'] ?? 1;
        $data['is_filterable'] = $data['is_filterable'] ?? 1;
        $data['is_system'] = $data['is_system'] ?? 0;
        if ((int) ($data['uitype_id'] ?? 0) === UiTypeId::Tags->value && !isset($data['is_global_search'])) {
            $data['is_global_search'] = 1;
        }
    }

    /**
     * Validates and enriches field payload during update lifecycle.
     *
     * @param array<string, mixed> $data Field data payload modified in-place.
     * @param array<string, mixed> $input Raw input data.
     * @param array<string, mixed> $snapshot Existing field record snapshot.
     * @param PermissionContext|null $context Actor security context.
     * @throws ValidationException When UiType validation fails.
     */
    public function enrichUpdate(
        array &$data,
        array $input,
        array $snapshot,
        ?PermissionContext $context = null
    ): void {
        $merged = array_merge($snapshot, $data);
        $error = $this->uiTypeValidator->validateAndEnrich($merged, $input, $context);
        if ($error !== null) {
            throw new ValidationException(['uitype_id' => $error]);
        }

        $data['picklist_id'] = $merged['picklist_id'] ?? null;
        $data['relation_module'] = $merged['relation_module'] ?? null;
        $data['relation_table'] = $merged['relation_table'] ?? null;
        $data['relation_key'] = $merged['relation_key'] ?? null;

        $this->enrichValidationRules($data, $input, $snapshot);
        $this->enrichColumnExpression($data);
        if (array_key_exists('is_global_search', $data)) {
            $this->syncSearchIndex(
                (int) ($merged['module_id'] ?? 0),
                (string) ($merged['field_key'] ?? ''),
                !empty($data['is_global_search'])
            );
        }
    }

    /**
     * Synchronizes physical table column after a new field record is created.
     *
     * @param array<string, mixed> $data Field record data.
     */
    public function handlePostCreate(array $data): void
    {
        $moduleId = (int) ($data['module_id'] ?? 0);
        $fieldKey = (string) ($data['field_key'] ?? '');
        $uitypeId = (int) ($data['uitype_id'] ?? 0);
        $defaultValue = isset($data['default_value']) ? (string) $data['default_value'] : null;

        if ($moduleId > 0 && $fieldKey !== '' && $uitypeId > 0) {
            $this->columnSynchronizer->ensureColumnExists($moduleId, $fieldKey, $uitypeId, $defaultValue);
            if (!empty($data['is_global_search'])) {
                $this->syncSearchIndex($moduleId, $fieldKey, true);
            }
        }
    }

    private function syncSearchIndex(int $moduleId, string $fieldKey, bool $isSearchable): void
    {
        if ($this->indexOptimizer === null || $moduleId <= 0 || $fieldKey === '') {
            return;
        }

        try {
            $targetModule = $this->metadata->findModuleById($moduleId);
            if ($targetModule->tableName === '') {
                return;
            }
            if ($isSearchable) {
                $this->indexOptimizer->createIndex($targetModule->tableName, $fieldKey);
            } else {
                $this->indexOptimizer->dropIndex($targetModule->tableName, $fieldKey);
            }
            $prefix = TierRegistry::extractTablePrefix($targetModule->tableName);
            if ($prefix !== null) {
                $pending = [$fieldKey => $isSearchable];
                $this->indexOptimizer->synchronizeFulltextIndex($targetModule->tableName, $prefix, $pending);
            }
        } catch (Exception $e) {
            error_log('[SystemFieldsLifecycleHandler] syncSearchIndex error: ' . $e->getMessage());
        }
    }

    /**
     * Auto-derives column_expression from module alias and field key.
     *
     * @param array<string, mixed> $data
     */
    private function enrichColumnExpression(array &$data): void
    {
        if (!isset($data['module_id'], $data['field_key']) || !empty($data['column_expression'])) {
            return;
        }

        try {
            $targetModule = $this->metadata->findModuleById((int) $data['module_id']);
            $data['column_expression'] = $targetModule->tableAlias . '.' . $data['field_key'];
        } catch (Exception) {
            $data['column_expression'] = 'c.' . $data['field_key'];
        }
    }

    /**
     * Merges form_display_mode and composite_fields into validation_rules JSON when provided.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     * @param array<string, mixed> $snapshot
     */
    private function enrichValidationRules(array &$data, array $input, array $snapshot = []): void
    {
        $rawRules = $data['validation_rules'] ?? $snapshot['validation_rules'] ?? null;
        $rules = is_array($rawRules) ? $rawRules : [];
        if (is_string($rawRules) && trim($rawRules) !== '') {
            $decoded = json_decode($rawRules, true);
            $rules = is_array($decoded) ? $decoded : [];
        }

        $changed = false;
        $allowedModes = ['icon_label_value', 'value_only', 'label_value', 'stacked_card'];
        $displayMode = (string) ($input['form_display_mode'] ?? $data['form_display_mode'] ?? '');
        if ($displayMode !== '' && in_array($displayMode, $allowedModes, true)) {
            $rules['form_display_mode'] = $displayMode;
            $changed = true;
        }

        $uitypeId = (int) ($data['uitype_id'] ?? $snapshot['uitype_id'] ?? 0);
        $compFields = $input['composite_fields'] ?? $data['composite_fields'] ?? null;
        if ($uitypeId === UiTypeId::VirtualComposite->value && is_array($compFields)) {
            $cleanComp = array_values(array_filter(array_map('trim', array_map('strval', $compFields))));
            if ($cleanComp !== []) {
                $rules['composite_fields'] = $cleanComp;
                $rules['separator'] = $rules['separator'] ?? ' ';
                $changed = true;
            }
        }

        if ($changed) {
            $data['validation_rules'] = json_encode($rules, JSON_UNESCAPED_UNICODE) ?: null;
        }
        unset($data['form_display_mode'], $data['composite_fields'], $data['hide_subfields']);
    }
}
