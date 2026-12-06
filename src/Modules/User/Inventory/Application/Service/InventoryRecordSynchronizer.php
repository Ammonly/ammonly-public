<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Inventory\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Sync\Application\Service\ShopOrderCrmSyncService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Service synchronizing header record field changes submitted alongside inventory items.
 */
final class InventoryRecordSynchronizer
{
    private const array EXCLUDED_KEYS = [
        'id', 'owner', 'owner_type', 'co_owners', 'special_access', 'is_locked',
        'created_by', 'order_status', 'created_at', 'updated_at', 'subtotal',
        'tax_total', 'discount_total', 'grand_total', 'items', 'previous_currency',
        'recalculate_currency_prices', '_csrf', '_token', 'is_fullscreen',
    ];

    public function __construct(
        private readonly MetadataRepositoryInterface $metadataRepository,
        private readonly ?RemoteInstanceEngineGatewayInterface $remoteGateway = null,
        private readonly ?PDO $pdo = null,
        private readonly ?InstanceContextManagerInterface $instanceContextManager = null,
        private readonly ?ShopOrderCrmSyncService $shopOrderSync = null,
        private readonly ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Updates remote parent record with fields submitted from form.
     *
     * @param array<string, mixed> $body
     */
    public function syncParentRecordFieldsRemote(
        UserInstance $instance,
        string $moduleName,
        int $recordId,
        array $body,
        ?PermissionContext $context = null
    ): void {
        if ($this->remoteGateway === null) {
            return;
        }
        if (($this->permissionGuard !== null || $context !== null)
            && ($context === null || !$context->isAuthenticated())
        ) {
            return;
        }

        $module = $this->metadataRepository->findModule($moduleName);
        $moduleFields = $this->metadataRepository->findFields((int) $module->id);
        $allowedFieldKeys = $this->extractAllowedFieldKeys($moduleFields, $moduleName, $context);

        $parentData = [];
        foreach ($body as $k => $v) {
            if (isset($allowedFieldKeys[$k]) && !is_array($v)) {
                $parentData[$k] = $v;
            }
        }

        if ($parentData === []) {
            return;
        }

        $this->remoteGateway->updateRecord($instance, $moduleName, $recordId, $parentData);
    }

    /**
     * Updates local parent record with fields submitted from form (enforcing mass-assignment & field CBAC).
     *
     * @param array<string, mixed> $body
     */
    public function syncParentRecordFieldsFromForm(
        object $module,
        int $recordId,
        array $body,
        ?PermissionContext $context = null
    ): void {
        $tableName = (string) ($module->tableName ?? '');
        if ($this->pdo === null || $tableName === '' || $this->isContextDenied($context)) {
            return;
        }

        SqlIdentifierValidator::assertIdentifier($tableName);
        $moduleName = (string) ($module->name ?? '');
        $moduleFields = $this->metadataRepository->findFields((int) ($module->id ?? 0));
        $allowedFieldKeys = $this->extractAllowedFieldKeys($moduleFields, $moduleName, $context);
        $parentData = $this->filterWritableParentData($body, $allowedFieldKeys);

        if ($parentData === []) {
            return;
        }

        $this->executeParentUpdate($this->pdo, $tableName, $recordId, $parentData);

        if ($moduleName === 'orders' || $tableName === AppTier::crm()->moduleTable('orders')) {
            ($this->shopOrderSync ?? ShopOrderCrmSyncService::createFromPdo($this->pdo))
                ->syncCrmOrderStatusToShop($recordId, null);
        }
    }

    private function isContextDenied(?PermissionContext $context): bool
    {
        return $context === null || !$context->isAuthenticated() || $this->permissionGuard === null;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, bool>  $allowedFieldKeys
     * @return array<string, mixed>
     */
    private function filterWritableParentData(array $body, array $allowedFieldKeys): array
    {
        $parentData = [];
        foreach ($body as $k => $v) {
            $key = (string) $k;
            if (isset($allowedFieldKeys[$key]) && !is_array($v)) {
                SqlIdentifierValidator::assertIdentifier($key);
                $parentData[$key] = $v;
            }
        }

        return $parentData;
    }

    /** @param array<string, mixed> $parentData */
    private function executeParentUpdate(PDO $pdo, string $tableName, int $recordId, array $parentData): void
    {
        $setClauses = [];
        $bindings = [':record_id' => $recordId];
        foreach ($parentData as $k => $val) {
            $pName = ':p_' . $k;
            $setClauses[] = "`{$k}` = {$pName}";
            $bindings[$pName] = ($val === '' ? null : $val);
        }
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $setClauses[] = $isSqlite ? "`updated_at` = datetime('now')" : '`updated_at` = CURRENT_TIMESTAMP(6)';

        $upSql = "UPDATE `{$tableName}` SET " . implode(', ', $setClauses) . " WHERE `id` = :record_id";
        $upStmt = $pdo->prepare($upSql);
        $upStmt->execute($bindings);
    }

    /**
     * @param string                           $moduleName
     * @param int                              $moduleId
     * @param int                              $recordId
     * @param mixed                            $fields
     * @param InventoryApplicationService      $inventoryService
     * @return array<int, array<string, mixed>>
     */
    public function loadRecordItems(
        string $moduleName,
        int $moduleId,
        int $recordId,
        mixed &$fields,
        InventoryApplicationService $inventoryService,
        ?PermissionContext $context = null
    ): array {
        if ($recordId <= 0) {
            $fields = $inventoryService->getInventoryFields($moduleId);

            return [];
        }
        if ($this->instanceContextManager?->isRemote() && $this->remoteGateway !== null) {
            $activeInstance = $this->instanceContextManager->getActiveInstance();
            if ($activeInstance !== null) {
                $remoteRes = $this->remoteGateway->fetchInventoryItems($activeInstance, $moduleName, $recordId);
                $remoteData = $remoteRes['data'] ?? $remoteRes;
                $fields = $remoteData['fields'] ?? $inventoryService->getInventoryFields($moduleId);
                return (array) ($remoteData['items'] ?? []);
            }
        }

        $fields = $inventoryService->getInventoryFields($moduleId);
        return $inventoryService->getRecordItems($moduleId, $recordId, $context);
    }

    /**
     * @param object                           $module
     * @param string                           $moduleName
     * @param int                              $recordId
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed>             $body
     * @param InventoryApplicationService      $inventoryService
     */
    public function persistSavedItems(
        object $module,
        string $moduleName,
        int $recordId,
        array $items,
        array $body,
        InventoryApplicationService $inventoryService,
        ?PermissionContext $context = null
    ): void {
        if ($this->instanceContextManager?->isRemote() && $this->remoteGateway !== null) {
            $activeInstance = $this->instanceContextManager->getActiveInstance();
            if ($activeInstance !== null) {
                $this->remoteGateway->saveInventoryItems($activeInstance, $moduleName, $recordId, $items);
                $this->syncParentRecordFieldsRemote($activeInstance, $moduleName, $recordId, $body, $context);
                return;
            }
        }

        $ownerId = $context !== null && $context->actorUserId > 0 ? $context->actorUserId : 1;
        $inventoryService->saveRecordItems($module->id, $recordId, $items, $ownerId, $context);
        $this->syncParentRecordFieldsFromForm($module, $recordId, $body, $context);
    }

    /**
     * Recalculates and synchronizes parent document totals after line item deletion.
     */
    public function syncAfterItemDeleted(
        object $module,
        int $recordId,
        InventoryApplicationService $inventoryService,
        \App\Core\Engine\Application\Service\InventoryCalculationService $calculationService,
        ?PermissionContext $context = null
    ): void {
        if ($recordId <= 0 || $this->isContextDenied($context)) {
            return;
        }

        $tableName = (string) ($module->tableName ?? '');
        if ($this->pdo === null || $tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return;
        }

        $remainingItems = $inventoryService->getRecordItems((int) ($module->id ?? 0), $recordId, $context);
        $baseCurrency = \App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver::getString(
            'default_currency',
            $this->pdo,
            null,
            'PLN'
        );
        [$docCurrency, $docRate] = $this->resolveParentCurrencyAndRate(
            $this->pdo,
            $tableName,
            $recordId,
            $baseCurrency
        );
        $calculated = $calculationService->calculateItemsSummary($remainingItems, $docCurrency, $docRate);
        $this->updateParentDocumentTotals($this->pdo, $module, $tableName, $recordId, $calculated['items']);
    }

    /** @return array{0: string, 1: float} */
    private function resolveParentCurrencyAndRate(
        PDO $pdo,
        string $tableName,
        int $recordId,
        string $fallbackCurrency
    ): array {
        $cols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        $sel = [];
        foreach (['currency', 'currency_code', 'exchange_rate'] as $c) {
            if (isset($cols[$c])) {
                $sel[] = "`{$c}`";
            }
        }
        if ($sel === []) {
            return [$fallbackCurrency, 1.0];
        }
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $pdo->prepare('SELECT ' . implode(', ', $sel) . " FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [$fallbackCurrency, 1.0];
        }
        $currency = trim((string) ($row['currency'] ?? $row['currency_code'] ?? $fallbackCurrency));
        $rate = isset($row['exchange_rate']) && is_numeric($row['exchange_rate']) && (float) $row['exchange_rate'] > 0
            ? (float) $row['exchange_rate']
            : 1.0;

        return [$currency !== '' ? $currency : $fallbackCurrency, $rate];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function updateParentDocumentTotals(
        PDO $pdo,
        object $module,
        string $tableName,
        int $recordId,
        array $items
    ): void {
        $cols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        if (!isset($cols['subtotal'], $cols['grand_total'])) {
            return;
        }

        $subtotal = 0.0;
        $taxTotal = 0.0;
        $discountTotal = 0.0;
        $grandTotal = 0.0;
        foreach ($items as $item) {
            $subtotal += (float) ($item['net_amount'] ?? 0.0);
            $taxTotal += (float) ($item['tax_amount'] ?? 0.0);
            $discountTotal += (float) ($item['discount_amount'] ?? 0.0);
            $grandTotal += (float) ($item['gross_amount'] ?? 0.0);
        }

        $setParts = [
            '`subtotal` = :subtotal',
            '`tax_total` = :tax_total',
            '`discount_total` = :discount_total',
            '`grand_total` = :grand_total',
        ];
        if (isset($cols['updated_at'])) {
            $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $setParts[] = $isSqlite ? "`updated_at` = datetime('now')" : '`updated_at` = CURRENT_TIMESTAMP(6)';
        }

        $accessClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $sql = 'UPDATE `' . $tableName . '` SET ' . implode(', ', $setParts)
            . " WHERE `id` = :record_id{$accessClause}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':subtotal'       => round($subtotal, 2),
            ':tax_total'      => round($taxTotal, 2),
            ':discount_total' => round($discountTotal, 2),
            ':grand_total'    => round($grandTotal, 2),
            ':record_id'      => $recordId,
        ]);

        $moduleName = (string) ($module->name ?? '');
        if ($moduleName === 'orders' || $tableName === AppTier::crm()->moduleTable('orders')) {
            ($this->shopOrderSync ?? ShopOrderCrmSyncService::createFromPdo($pdo))
                ->syncCrmOrderStatusToShop($recordId, null);
        }
    }

    /**
     * @param list<\App\Core\Engine\Domain\Model\FieldMetadata> $fields
     * @return array<string, bool>
     */
    private function extractAllowedFieldKeys(
        array $fields,
        string $moduleName = '',
        ?PermissionContext $context = null
    ): array {
        $guard = $this->permissionGuard;
        if ($guard === null || $context === null) {
            return [];
        }
        $allowed = [];
        foreach ($fields as $f) {
            $key = $f->fieldKey;
            if (in_array($key, self::EXCLUDED_KEYS, true) || $f->isReadonly) {
                continue;
            }
            if ($moduleName !== '' && !$guard->canField($context, $moduleName, $key, 'write')) {
                continue;
            }
            $allowed[$key] = true;
        }

        return $allowed;
    }
}
