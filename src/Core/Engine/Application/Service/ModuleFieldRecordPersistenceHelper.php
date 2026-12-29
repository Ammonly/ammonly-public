<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Domain\Repository\EngineFieldSchemaRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineFieldSchemaRepository;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Persists and manages module field metadata records, composite expressions, and compensating rollbacks.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class ModuleFieldRecordPersistenceHelper
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private EngineFieldSchemaRepositoryInterface $fieldRepo;

    public function __construct(
        PDO $pdo,
        string $tablePrefix,
        ?EngineFieldSchemaRepositoryInterface $fieldRepo = null,
    ) {
        $this->fieldRepo = $fieldRepo ?? new SqlEngineFieldSchemaRepository($pdo, $tablePrefix);
    }

    /** Checks if a field key already exists within the target module. */
    public function fieldKeyExists(int $moduleId, string $fieldKey): bool
    {
        return $this->fieldRepo->fieldKeyExists($moduleId, $fieldKey);
    }

    /** Deletes a newly inserted field metadata row when physical column synchronization fails. */
    public function deleteFieldRecord(int $moduleId, int $fieldId): void
    {
        $this->fieldRepo->deleteFieldRecord($moduleId, $fieldId);
    }

    /**
     * Inserts the field metadata record into the database and returns its primary ID.
     *
     * @param array<string, mixed> $body
     */
    public function insertFieldRecord(
        int $moduleId,
        string $fieldKey,
        string $label,
        int $uitypeId,
        array $body,
        PermissionContext $context
    ): int {
        $isComposite = $uitypeId === UiTypeId::VirtualComposite->value || !empty($body['composite_fields']);
        $compositeKeys = $isComposite ? $this->resolveCompositeKeys($body['composite_fields'] ?? []) : [];
        $creationCtx = $this->fieldRepo->fetchFieldCreationContext($moduleId, $compositeKeys);
        $tableAlias = $creationCtx['alias'];
        $columnExpression = $tableAlias . '.' . $fieldKey;
        $validationRules = $this->resolveCompositeFieldConfig(
            $moduleId,
            $tableAlias,
            $compositeKeys,
            $creationCtx['expressions'],
            $body,
            $columnExpression
        );

        $fieldMeta = [
            'module_id'         => $moduleId,
            'field_key'         => $fieldKey,
            'label'             => $label,
            'uitype_id'         => $uitypeId,
            'column_expression' => $columnExpression,
            'validation_rules'  => $validationRules,
            'sort_order'        => $creationCtx['sort_order'],
        ];

        return $this->fieldRepo->insertFieldRow($this->buildFieldInsertParams($fieldMeta, $body, $context));
    }

    /** @return array{0: string|null, 1: string|null} */
    public function resolveRelationMetadata(?string $relationModule): array
    {
        if ($relationModule === null || $relationModule === '') {
            return [null, null];
        }

        return $this->fieldRepo->resolveRelationMetadata($relationModule);
    }

    /** @param array<int, string> $compositeKeys */
    public function hideSubfields(int $moduleId, array $compositeKeys): void
    {
        $this->fieldRepo->hideSubfields($moduleId, array_values($compositeKeys), date(self::SQL_DATETIME_FORMAT));
    }

    /**
     * @param list<string>          $compositeKeys
     * @param array<string, string> $expressionsMap
     * @param array<string, mixed>  $body
     */
    private function resolveCompositeFieldConfig(
        int $moduleId,
        string $tableAlias,
        array $compositeKeys,
        array $expressionsMap,
        array $body,
        string &$columnExpression
    ): ?string {
        if ($compositeKeys === []) {
            return null;
        }

        $expressions = [];
        foreach ($compositeKeys as $key) {
            $expr = $expressionsMap[$key] ?? ($tableAlias . '.' . $key);
            $expressions[] = "NULLIF({$expr}, '')";
        }
        $columnExpression = "CONCAT_WS(' ', " . implode(', ', $expressions) . ')';
        if (!empty($body['hide_subfields'])) {
            $this->hideSubfields($moduleId, $compositeKeys);
        }

        $rules = ['composite_fields' => $compositeKeys, 'separator' => ' '];
        $hasPostalOrCity = in_array('address_postal_code', $compositeKeys, true)
            || in_array('address_city', $compositeKeys, true);
        if (in_array('address_building_number', $compositeKeys, true) && $hasPostalOrCity) {
            $rules['format'] = 'address';
        }

        return JsonArrayHelper::encode($rules, '');
    }

    /**
     * @param array<string, mixed> $fieldMeta
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function buildFieldInsertParams(array $fieldMeta, array $body, PermissionContext $context): array
    {
        [$relModule, $relTable, $relKey] = $this->resolveRelationParams($body);
        $now = date(self::SQL_DATETIME_FORMAT);

        return [
            ':module_id'         => (int) $fieldMeta['module_id'],
            ':field_key'         => (string) $fieldMeta['field_key'],
            ':column_expression' => (string) $fieldMeta['column_expression'],
            ':label'             => (string) $fieldMeta['label'],
            ':uitype_id'         => (int) $fieldMeta['uitype_id'],
            ':section_id'        => !empty($body['section_id']) && (int) $body['section_id'] > 0
                ? (int) $body['section_id'] : null,
            ':picklist_id'       => !empty($body['picklist_id']) && (int) $body['picklist_id'] > 0
                ? (int) $body['picklist_id'] : null,
            ':relation_module'   => $relModule,
            ':relation_table'    => $relTable,
            ':relation_key'      => $relKey,
            ':placeholder'       => $this->cleanOptionalString($body['placeholder'] ?? null),
            ':default_value'     => $this->cleanOptionalString($body['default_value'] ?? null),
            ':hidden_views'      => $this->resolveHiddenViews($body['hidden_views'] ?? null),
            ':validation_rules'  => $fieldMeta['validation_rules'] ?? null,
            ':is_mandatory'      => empty($body['is_mandatory']) ? 0 : 1,
            ':is_unique'         => empty($body['is_unique']) ? 0 : 1,
            ':is_quick_create'   => empty($body['is_quick_create']) ? 0 : 1,
            ':is_global_search'  => empty($body['is_global_search']) ? 0 : 1,
            ':sort_order'        => (int) $fieldMeta['sort_order'],
            ':created_by'        => $context->actorUserId,
            ':owner'             => $context->actorUserId,
            ':created_at'        => $now,
            ':updated_at'        => $now,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: string|null, 1: string|null, 2: string|null}
     */
    private function resolveRelationParams(array $body): array
    {
        $relModule = !empty($body['relation_module']) ? trim((string) $body['relation_module']) : null;
        $relTable = !empty($body['relation_table']) ? (string) $body['relation_table'] : null;
        $relKey = !empty($body['relation_key']) ? (string) $body['relation_key'] : null;
        if ($relModule !== null && ($relTable === null || $relKey === null)) {
            [$relTable, $relKey] = $this->resolveRelationMetadata($relModule);
        }

        return [
            $relModule !== null ? SqlIdentifierValidator::assertIdentifier($relModule) : null,
            $relTable !== null ? SqlIdentifierValidator::assertIdentifier($relTable) : null,
            $relKey !== null ? SqlIdentifierValidator::assertIdentifier($relKey) : null,
        ];
    }

    private function cleanOptionalString(mixed $val): ?string
    {
        $trimmed = trim((string) ($val ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }

    private function resolveHiddenViews(mixed $hiddenViews): ?string
    {
        if (is_array($hiddenViews)) {
            $filtered = array_filter(array_map('trim', array_map('strval', $hiddenViews)));

            return $filtered !== [] ? implode(',', $filtered) : null;
        }

        return (is_string($hiddenViews) && trim($hiddenViews) !== '') ? trim($hiddenViews) : null;
    }

    /** @return list<string> */
    private function resolveCompositeKeys(mixed $compositeFields): array
    {
        if (!is_array($compositeFields)) {
            return [];
        }
        $keys = array_values(array_filter(array_map('trim', array_map('strval', $compositeFields))));
        foreach ($keys as $k) {
            SqlIdentifierValidator::assertIdentifier($k);
        }

        return $keys;
    }
}
