<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Domain\Repository\LineItemFieldRepositoryInterface;
use App\Core\Engine\Domain\Repository\LineItemRecordRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use InvalidArgumentException;
use PDO;

readonly class LineItemsApplicationService
{
    private const string FIELD_KEY = 'field_key';
    private const string OP_READ = 'read';
    private const string OP_EDIT = 'edit';

    public function __construct(
        private LineItemFieldRepositoryInterface $lineItemFieldRepository,
        private MetadataRepositoryInterface $metadataRepository,
        private LineItemsSchemaEngine $schemaEngine,
        private ?LineItemRecordRepositoryInterface $lineItemRecordRepository = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PDO $pdo = null,
        private LineItemParentAccessGuard $accessGuard = new LineItemParentAccessGuard(),
    ) {
    }

    /**
     * Enables line-items functionality for a specific module.
     * Provisions the base dynamic line-items table and registers default columns.
     */
    public function enableLineItemsForModule(int $moduleId, ?PermissionContext $context = null): void
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);

        $module = $this->metadataRepository->findModuleById($moduleId);
        LineItemsSchemaEngine::deriveLineItemsTableName($module->tableName);

        $this->schemaEngine->provisionBaseLineItemsTable($moduleId, $module->tableName, $module->name, $context);

        $existing = $this->lineItemFieldRepository->findByModule($moduleId);
        if ($existing === []) {
            foreach ($this->defaultLineItemFields() as $field) {
                $field['module_id'] = $moduleId;
                $this->lineItemFieldRepository->create($field);
            }
        }
    }

    /**
     * Adds a new field to the line-items table of a module.
     *
     * @param int                  $moduleId Target module ID.
     * @param array<string, mixed> $data     Field metadata payload.
     * @return int Inserted field ID.
     */
    public function addLineItemField(int $moduleId, array $data, ?PermissionContext $context = null): int
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);

        $module = $this->metadataRepository->findModuleById($moduleId);
        $lineItemsTableName = LineItemsSchemaEngine::deriveLineItemsTableName($module->tableName);

        $columnName = (string) ($data[self::FIELD_KEY] ?? '');
        if ($columnName === '') {
            throw new InvalidArgumentException('Field key is required.');
        }
        SqlIdentifierValidator::assertIdentifier($columnName, 'line item column');

        $sqlType = $this->resolveLineItemColumnSqlType($data);
        $this->schemaEngine->addLineItemsColumn($lineItemsTableName, $columnName, $sqlType, $context);

        $data['module_id'] = $moduleId;

        return $this->lineItemFieldRepository->create($data);
    }

    public function getMetadataRepository(): MetadataRepositoryInterface
    {
        return $this->metadataRepository;
    }

    public function findModuleById(int $moduleId): ModuleMetadata
    {
        return $this->metadataRepository->findModuleById($moduleId);
    }

    public function findModule(string $moduleName): ModuleMetadata
    {
        return $this->metadataRepository->findModule($moduleName);
    }

    /**
     * Lists all line-item fields for a module.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getLineItemFields(int $moduleId): array
    {
        return $this->lineItemFieldRepository->findByModule($moduleId);
    }

    /**
     * Updates an existing line-item field (requires module_builder capability).
     *
     * @param int                  $fieldId Field primary key.
     * @param array<string, mixed> $data    Updated attributes.
     */
    public function updateLineItemField(int $fieldId, array $data, ?PermissionContext $context = null): void
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);
        if (isset($data[self::FIELD_KEY]) && (string) $data[self::FIELD_KEY] !== '') {
            SqlIdentifierValidator::assertIdentifier((string) $data[self::FIELD_KEY], 'line item column');
        }

        $this->lineItemFieldRepository->update($fieldId, $data);
    }

    /**
     * Deletes a line-item field by ID (requires module_builder capability).
     */
    public function deleteLineItemField(int $fieldId, ?PermissionContext $context = null): void
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);

        $this->lineItemFieldRepository->delete($fieldId);
    }

    /**
     * Resolves and validates the line-items table name for a module.
     */
    public function getLineItemsTableName(int $moduleId): string
    {
        $module = $this->metadataRepository->findModuleById($moduleId);

        return LineItemsSchemaEngine::deriveLineItemsTableName($module->tableName);
    }

    /**
     * Retrieves all line items for a specific document after enforcing parent-record BOLA.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRecordItems(int $moduleId, int $recordId, ?PermissionContext $context = null): array
    {
        $module = $this->metadataRepository->findModuleById($moduleId);
        $tableName = LineItemsSchemaEngine::deriveLineItemsTableName($module->tableName);
        $this->accessGuard->assertParentRecordAccess(
            $this->resolveGuard(),
            $this->resolvePdo(),
            $module,
            $recordId,
            self::OP_READ,
            $context
        );

        if ($this->lineItemRecordRepository === null) {
            return [];
        }

        return $this->lineItemRecordRepository->findItems($tableName, $recordId);
    }

    /**
     * Saves all line items for a document after enforcing parent-record edit BOLA.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function saveRecordItems(
        int $moduleId,
        int $recordId,
        array $items,
        int $owner = 1,
        ?PermissionContext $context = null
    ): void {
        $module = $this->metadataRepository->findModuleById($moduleId);
        $tableName = LineItemsSchemaEngine::deriveLineItemsTableName($module->tableName);
        $this->accessGuard->assertParentRecordAccess(
            $this->resolveGuard(),
            $this->resolvePdo(),
            $module,
            $recordId,
            self::OP_EDIT,
            $context
        );

        if ($this->lineItemRecordRepository === null) {
            return;
        }

        $this->lineItemRecordRepository->saveItems($tableName, $recordId, $items, $owner);
    }

    /**
     * Deletes a specific line item after enforcing parent-record edit BOLA.
     */
    public function deleteRecordItem(
        int $moduleId,
        int $itemId,
        ?int $recordId = null,
        ?PermissionContext $context = null
    ): bool {
        $module = $this->metadataRepository->findModuleById($moduleId);
        $tableName = LineItemsSchemaEngine::deriveLineItemsTableName($module->tableName);
        $this->accessGuard->assertModuleActionAuthorized($this->resolveGuard(), $module, self::OP_EDIT, $context);

        if ($this->lineItemRecordRepository === null || $itemId <= 0) {
            return false;
        }

        $pdo = $this->resolvePdo();
        $effectiveRecordId = ($recordId !== null && $recordId > 0)
            ? $recordId
            : $this->accessGuard->resolveParentRecordIdForItem($pdo, $tableName, $itemId);
        if ($effectiveRecordId === null || $effectiveRecordId <= 0) {
            return false;
        }

        $this->accessGuard->assertParentRecordAccess(
            $this->resolveGuard(),
            $pdo,
            $module,
            $effectiveRecordId,
            self::OP_EDIT,
            $context
        );

        return $this->lineItemRecordRepository->deleteItem($tableName, $itemId, $effectiveRecordId);
    }

    private function resolveGuard(): ?PermissionGuard
    {
        return $this->permissionGuard ?? $this->schemaEngine->getPermissionGuard();
    }

    private function resolvePdo(): PDO
    {
        return $this->pdo ?? $this->schemaEngine->resolveConnection();
    }

    /** @param array<string, mixed> $data */
    private function resolveLineItemColumnSqlType(array $data): string
    {
        $explicit = trim((string) ($data['sql_type'] ?? ($data['column_type'] ?? '')));
        if ($explicit !== '') {
            return $explicit;
        }
        $uiName = trim((string) ($data['uitype'] ?? ($data['uitype_name'] ?? '')));
        $byName = $uiName !== '' ? UiTypeMetadataCatalog::getDefinition($uiName) : null;
        $resolved = trim((string) ($byName['sql_type'] ?? ''));
        $uiId = (int) ($data['uitype_id'] ?? 0);
        if ($resolved === '' && $uiId > 0) {
            $resolved = UiTypeId::tryFrom($uiId)?->defaultSqlType() ?? '';
        }

        return $resolved !== '' ? $resolved : UiTypeId::StringInput->defaultSqlType();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function defaultLineItemFields(): array
    {
        return [
            [
                self::FIELD_KEY => 'item_name', 'label' => 'Item Name / Description',
                'uitype_id' => UiTypeId::StringInput->value,
                'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 10,
            ],
            [
                self::FIELD_KEY => 'quantity', 'label' => 'Quantity',
                'uitype_id' => UiTypeId::DecimalNumber->value,
                'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 20,
            ],
            [
                self::FIELD_KEY => 'unit_price', 'label' => 'Unit Price (Net)',
                'uitype_id' => UiTypeId::CurrencyAmount->value,
                'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 30,
            ],
            [
                self::FIELD_KEY => 'discount_percent', 'label' => 'Discount (%)',
                'uitype_id' => UiTypeId::DecimalNumber->value,
                'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 40,
            ],
            [
                self::FIELD_KEY => 'net_amount', 'label' => 'Net Amount',
                'uitype_id' => UiTypeId::CurrencyAmount->value,
                'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 50,
            ],
            [
                self::FIELD_KEY => 'tax_percent', 'label' => 'Tax (%)',
                'uitype_id' => UiTypeId::DecimalNumber->value,
                'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 60,
            ],
            [
                self::FIELD_KEY => 'tax_amount', 'label' => 'Tax Amount',
                'uitype_id' => UiTypeId::CurrencyAmount->value,
                'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 70,
            ],
            [
                self::FIELD_KEY => 'gross_amount', 'label' => 'Gross Amount',
                'uitype_id' => UiTypeId::CurrencyAmount->value,
                'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 80,
            ],
            [
                self::FIELD_KEY => 'comment', 'label' => 'Comment',
                'uitype_id' => UiTypeId::TextArea->value,
                'is_mandatory' => 0, 'is_system' => 0, 'sort_order' => 90,
            ],
        ];
    }
}
