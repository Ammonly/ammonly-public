<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\InventoryFieldRepositoryInterface;
use App\Core\Engine\Domain\Repository\InventoryRecordRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use InvalidArgumentException;
use PDO;

readonly class InventoryApplicationService
{
    private const string FIELD_KEY = 'field_key';
    private const string OP_READ = 'read';
    private const string OP_EDIT = 'edit';

    public function __construct(
        private InventoryFieldRepositoryInterface $inventoryFieldRepository,
        private MetadataRepositoryInterface $metadataRepository,
        private InventorySchemaEngine $schemaEngine,
        private ?InventoryRecordRepositoryInterface $inventoryRecordRepository = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PDO $pdo = null,
        private InventoryParentAccessGuard $accessGuard = new InventoryParentAccessGuard(),
    ) {
    }

    /**
     * Enables inventory functionality for a specific module.
     * Provisions the base dynamic inventory table and registers default columns.
     */
    public function enableInventoryForModule(int $moduleId, ?PermissionContext $context = null): void
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);

        $module = $this->metadataRepository->findModuleById($moduleId);
        InventorySchemaEngine::deriveInventoryTableName($module->tableName);

        $this->schemaEngine->provisionBaseInventoryTable($moduleId, $module->tableName, $module->name, $context);

        $existing = $this->inventoryFieldRepository->findByModule($moduleId);
        if ($existing === []) {
            foreach ($this->defaultInventoryFields() as $field) {
                $field['module_id'] = $moduleId;
                $this->inventoryFieldRepository->create($field);
            }
        }
    }

    /**
     * Adds a new field to the inventory table of a module.
     *
     * @param int                  $moduleId Target module ID.
     * @param array<string, mixed> $data     Field metadata payload.
     * @return int Inserted field ID.
     */
    public function addInventoryField(int $moduleId, array $data, ?PermissionContext $context = null): int
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);

        $module = $this->metadataRepository->findModuleById($moduleId);
        $inventoryTableName = InventorySchemaEngine::deriveInventoryTableName($module->tableName);

        $columnName = (string) ($data[self::FIELD_KEY] ?? '');
        if ($columnName === '') {
            throw new InvalidArgumentException('Field key is required.');
        }
        SqlIdentifierValidator::assertIdentifier($columnName, 'inventory column');

        $this->schemaEngine->addInventoryColumn($inventoryTableName, $columnName, 'VARCHAR(255)', $context);

        $data['module_id'] = $moduleId;

        return $this->inventoryFieldRepository->create($data);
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
     * Lists all inventory fields for a module.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getInventoryFields(int $moduleId): array
    {
        return $this->inventoryFieldRepository->findByModule($moduleId);
    }

    /**
     * Updates an existing inventory field (requires module_builder capability).
     *
     * @param int                  $fieldId Field primary key.
     * @param array<string, mixed> $data    Updated attributes.
     */
    public function updateInventoryField(int $fieldId, array $data, ?PermissionContext $context = null): void
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);
        if (isset($data[self::FIELD_KEY]) && (string) $data[self::FIELD_KEY] !== '') {
            SqlIdentifierValidator::assertIdentifier((string) $data[self::FIELD_KEY], 'inventory column');
        }

        $this->inventoryFieldRepository->update($fieldId, $data);
    }

    /**
     * Deletes an inventory field by ID (requires module_builder capability).
     */
    public function deleteInventoryField(int $fieldId, ?PermissionContext $context = null): void
    {
        $this->accessGuard->assertBuilderAuthorized($this->resolveGuard(), $context);

        $this->inventoryFieldRepository->delete($fieldId);
    }

    /**
     * Resolves and validates the inventory table name for a module.
     */
    public function getInventoryTableName(int $moduleId): string
    {
        $module = $this->metadataRepository->findModuleById($moduleId);

        return InventorySchemaEngine::deriveInventoryTableName($module->tableName);
    }

    /**
     * Retrieves all inventory line items for a specific document after enforcing parent-record BOLA.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRecordItems(int $moduleId, int $recordId, ?PermissionContext $context = null): array
    {
        $module = $this->metadataRepository->findModuleById($moduleId);
        $tableName = InventorySchemaEngine::deriveInventoryTableName($module->tableName);
        $this->accessGuard->assertParentRecordAccess(
            $this->resolveGuard(),
            $this->resolvePdo(),
            $module,
            $recordId,
            self::OP_READ,
            $context
        );

        if ($this->inventoryRecordRepository === null) {
            return [];
        }

        return $this->inventoryRecordRepository->findItems($tableName, $recordId);
    }

    /**
     * Saves all inventory line items for a document after enforcing parent-record edit BOLA.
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
        $tableName = InventorySchemaEngine::deriveInventoryTableName($module->tableName);
        $this->accessGuard->assertParentRecordAccess(
            $this->resolveGuard(),
            $this->resolvePdo(),
            $module,
            $recordId,
            self::OP_EDIT,
            $context
        );

        if ($this->inventoryRecordRepository === null) {
            return;
        }

        $this->inventoryRecordRepository->saveItems($tableName, $recordId, $items, $owner);
    }

    /**
     * Deletes a specific inventory line item after enforcing parent-record edit BOLA.
     */
    public function deleteRecordItem(
        int $moduleId,
        int $itemId,
        ?int $recordId = null,
        ?PermissionContext $context = null
    ): bool {
        $module = $this->metadataRepository->findModuleById($moduleId);
        $tableName = InventorySchemaEngine::deriveInventoryTableName($module->tableName);
        $this->accessGuard->assertModuleActionAuthorized($this->resolveGuard(), $module, self::OP_EDIT, $context);

        if ($this->inventoryRecordRepository === null || $itemId <= 0) {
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

        return $this->inventoryRecordRepository->deleteItem($tableName, $itemId, $effectiveRecordId);
    }

    private function resolveGuard(): ?PermissionGuard
    {
        return $this->permissionGuard ?? $this->schemaEngine->getPermissionGuard();
    }

    private function resolvePdo(): PDO
    {
        return $this->pdo ?? $this->schemaEngine->resolveConnection();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function defaultInventoryFields(): array
    {
        return [
            [
                self::FIELD_KEY => 'item_name', 'label' => 'Item Name / Description',
                'uitype_id' => 1, 'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 10,
            ],
            [
                self::FIELD_KEY => 'quantity', 'label' => 'Quantity',
                'uitype_id' => 7, 'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 20,
            ],
            [
                self::FIELD_KEY => 'unit_price', 'label' => 'Unit Price (Net)',
                'uitype_id' => 71, 'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 30,
            ],
            [
                self::FIELD_KEY => 'discount_percent', 'label' => 'Discount (%)',
                'uitype_id' => 9, 'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 40,
            ],
            [
                self::FIELD_KEY => 'net_amount', 'label' => 'Net Amount',
                'uitype_id' => 71, 'is_mandatory' => 1, 'is_system' => 1, 'sort_order' => 50,
            ],
            [
                self::FIELD_KEY => 'tax_percent', 'label' => 'Tax (%)',
                'uitype_id' => 9, 'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 60,
            ],
            [
                self::FIELD_KEY => 'tax_amount', 'label' => 'Tax Amount',
                'uitype_id' => 71, 'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 70,
            ],
            [
                self::FIELD_KEY => 'gross_amount', 'label' => 'Gross Amount',
                'uitype_id' => 71, 'is_mandatory' => 0, 'is_system' => 1, 'sort_order' => 80,
            ],
            [
                self::FIELD_KEY => 'comment', 'label' => 'Comment',
                'uitype_id' => 19, 'is_mandatory' => 0, 'is_system' => 0, 'sort_order' => 90,
            ],
        ];
    }
}
