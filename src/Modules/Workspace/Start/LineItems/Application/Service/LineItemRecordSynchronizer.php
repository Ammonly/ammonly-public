<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Application\Service\LineItemsCalculationService;
use App\Core\Engine\Application\Service\LineItemMarginCalculator;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsOrderWorkspaceSyncService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Start\LineItems\Infrastructure\Repository\SqlLineItemParentHeaderRepository;
use PDO;

/**
 * Service synchronizing header record field changes submitted alongside inventory items.
 */
final class LineItemRecordSynchronizer
{
    private const array EXCLUDED_KEYS = [
        'id', 'owner', 'owner_type', 'co_owners', 'special_access', 'is_locked',
        'is_immutable', 'created_by', 'order_status', 'invoice_status', 'payment_status', 'document_status',
        'quote_stage', 'quote_status', 'ksef_number', 'ksef_sync_status', 'created_at',
        'updated_at', 'subtotal', 'tax_total', 'discount_total', 'grand_total', 'items',
        'previous_currency', 'recalculate_currency_prices', '_csrf', '_token', 'is_fullscreen',
        'resolved_currency', 'resolved_exchange_rate',
    ];

    private readonly SqlLineItemParentHeaderRepository $headerRepository;

    public function __construct(
        private readonly MetadataRepositoryInterface $metadataRepository,
        private readonly ?RemoteInstanceEngineGatewayInterface $remoteGateway = null,
        private readonly ?PDO $pdo = null,
        private readonly ?InstanceContextManagerInterface $instanceContextManager = null,
        private readonly ?CmsOrderWorkspaceSyncService $cmsOrderSync = null,
        private readonly ?PermissionGuard $permissionGuard = null,
        private readonly ?UniversalCrudServiceInterface $crudService = null,
        ?SqlLineItemParentHeaderRepository $headerRepository = null,
    ) {
        $this->headerRepository = $headerRepository ?? new SqlLineItemParentHeaderRepository();
    }

    public static function fromSource(
        ?self $synchronizer,
        object $metadataSource,
        ?RemoteInstanceEngineGatewayInterface $remoteGateway = null,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PermissionGuard $permissionGuard = null,
    ): self {
        if ($synchronizer !== null) {
            return $synchronizer;
        }
        if ($metadataSource instanceof self) {
            return $metadataSource;
        }
        if (!$metadataSource instanceof MetadataRepositoryInterface) {
            throw new \InvalidArgumentException('Unsupported LineItem metadata source.');
        }

        return new self(
            $metadataSource,
            $remoteGateway,
            null,
            $instanceContextManager,
            null,
            $permissionGuard
        );
    }

    public function findModule(string $moduleName): ModuleMetadata
    {
        return $this->metadataRepository->findModule($moduleName);
    }

    public function hasRuleSource(): bool
    {
        return $this->pdo !== null;
    }

    /** @return array<string, array<string, mixed>> */
    public function loadLineValidationRules(object $module): array
    {
        return $this->headerRepository->loadInventoryFieldValidationRules(
            $this->pdo,
            (int) ($module->id ?? 0),
            (string) ($module->tableName ?? '')
        );
    }

    /** @return array<string, array<string, mixed>> */
    public function resolveLineValidationRulesForModule(string $moduleName): array
    {
        if ($this->pdo === null || trim($moduleName) === '') {
            return [];
        }

        return $this->loadLineValidationRules($this->metadataRepository->findModule($moduleName));
    }

    /** @param array<string, mixed> $body */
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
        $parentData = array_filter(
            $body,
            static fn(mixed $v, int|string $k): bool => isset($allowedFieldKeys[(string) $k]) && !is_array($v),
            ARRAY_FILTER_USE_BOTH
        );

        if ($parentData !== []) {
            $this->remoteGateway->updateRecord($instance, $moduleName, $recordId, $parentData);
        }
    }

    /** @param array<string, mixed> $body */
    public function syncParentRecordFieldsFromForm(
        object $module,
        int $recordId,
        array $body,
        ?PermissionContext $context = null
    ): void {
        $tableName = (string) ($module->tableName ?? '');
        if ($tableName === '' || $this->isContextDenied($context)) {
            return;
        }
        SqlIdentifierValidator::assertIdentifier($tableName);
        $moduleName = (string) ($module->name ?? '');
        $moduleFields = $this->metadataRepository->findFields((int) ($module->id ?? 0));
        $parentData = $this->filterWritableParentData(
            $body,
            $this->extractAllowedFieldKeys($moduleFields, $moduleName, $context)
        );
        if ($parentData === []) {
            return;
        }
        if ($this->crudService !== null && $context !== null && $moduleName !== '') {
            $this->crudService->update($moduleName, $recordId, $parentData, $context);
            return;
        }
        if ($this->pdo !== null) {
            $this->assertParentRecordNotLocked($this->pdo, $moduleName, $tableName, $recordId, $context);
            $this->headerRepository->executeParentUpdate($this->pdo, $tableName, $recordId, $parentData);
            $this->syncShopOrderIfApplicable($this->pdo, $moduleName, $tableName, $recordId);
        }
    }

    private function assertParentRecordNotLocked(
        PDO $pdo,
        string $moduleName,
        string $tableName,
        int $recordId,
        ?PermissionContext $context
    ): void {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $tableName));
        if ($cols === []) {
            return;
        }
        $row = (new RecordSecurityRowReader())->fetch($pdo, $tableName, $recordId, $cols);
        if ($row === null) {
            return;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($tableName)) ?? '';
        $reason = (new BusinessRecordStateLockGuard($pdo, $prefix))
            ->detectMutationBlockReason($moduleName, $row, 'edit_items', [], [], $context, $this->permissionGuard);
        if ($reason !== null) {
            throw new PermissionDeniedException(
                sprintf('Record #%d in module "%s" is locked (%s).', $recordId, $moduleName, $reason)
            );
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

    /** @return array<int, array<string, mixed>> */
    public function loadRecordItems(
        string $moduleName,
        int $moduleId,
        int $recordId,
        mixed &$fields,
        LineItemsApplicationService $inventoryService,
        ?PermissionContext $context = null
    ): array {
        if ($recordId <= 0) {
            $fields = $inventoryService->getLineItemFields($moduleId);
            return [];
        }
        if ($this->instanceContextManager?->isRemote() && $this->remoteGateway !== null) {
            $activeInstance = $this->instanceContextManager->getActiveInstance();
            if ($activeInstance !== null) {
                $remoteRes = $this->remoteGateway->fetchLineItems($activeInstance, $moduleName, $recordId);
                $remoteData = $remoteRes['data'] ?? $remoteRes;
                $fields = $remoteData['fields'] ?? $inventoryService->getLineItemFields($moduleId);
                return (array) ($remoteData['items'] ?? []);
            }
        }

        $fields = $inventoryService->getLineItemFields($moduleId);
        return $inventoryService->getRecordItems($moduleId, $recordId, $context);
    }

    /** @param array<int, array<string, mixed>> $items @param array<string, mixed> $body */
    public function persistSavedItems(
        object $module, string $moduleName, int $recordId, array $items,
        array $body, LineItemsApplicationService $inventoryService, ?PermissionContext $context = null
    ): void {
        $lineRules = $this->loadLineValidationRules($module);
        foreach ((isset($body['items']) && is_array($body['items'])) ? $body['items'] : [] as $rawItem) {
            if (is_array($rawItem)) {
                LineItemMarginCalculator::assertValidLineItem($rawItem, $lineRules);
            }
        }
        array_walk(
            $items,
            static fn(array $row) => LineItemMarginCalculator::assertValidLineItem($row, $lineRules)
        );

        if ($this->instanceContextManager?->isRemote() && $this->remoteGateway !== null) {
            $activeInstance = $this->instanceContextManager->getActiveInstance();
            if ($activeInstance !== null) {
                $this->remoteGateway->saveLineItems($activeInstance, $moduleName, $recordId, $items);
                $this->syncParentRecordFieldsRemote($activeInstance, $moduleName, $recordId, $body, $context);
                return;
            }
        }
        $tableName = (string) ($module->tableName ?? '');
        if ($this->pdo !== null && $tableName !== '' && !$this->isContextDenied($context)) {
            $this->assertParentRecordNotLocked($this->pdo, $moduleName, $tableName, $recordId, $context);
        }
        $ownerId = $context !== null && $context->actorUserId > 0 ? $context->actorUserId : 1;
        $inventoryService->saveRecordItems($module->id, $recordId, $items, $ownerId, $context);
        $this->syncParentRecordFieldsFromForm($module, $recordId, $body, $context);
        if ($this->pdo !== null && $tableName !== '' && !$this->isContextDenied($context)) {
            $this->headerRepository->syncDerivedDocumentHeader($this->pdo, $tableName, $recordId, $items, $body);
        }
    }

    public function syncAfterItemDeleted(
        object $module, int $recordId, LineItemsApplicationService $inventoryService,
        LineItemsCalculationService $calculationService, ?PermissionContext $context = null
    ): void {
        if ($recordId <= 0 || $this->isContextDenied($context)) {
            return;
        }
        $tableName = (string) ($module->tableName ?? '');
        if ($this->pdo === null || $tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return;
        }
        $moduleName = (string) ($module->name ?? '');
        $this->assertParentRecordNotLocked($this->pdo, $moduleName, $tableName, $recordId, $context);
        $remainingItems = $inventoryService->getRecordItems((int) ($module->id ?? 0), $recordId, $context);
        $baseCurrency = RuntimeSettingResolver::getString('default_currency', $this->pdo, null, '');
        [$docCurrency, $docRate] = $this->headerRepository->resolveParentCurrencyAndRate(
            $this->pdo, $tableName, $recordId, $baseCurrency
        );
        $calculated = $calculationService->calculateItemsSummary($remainingItems, $docCurrency, $docRate);
        $this->headerRepository->updateParentDocumentTotals($this->pdo, $tableName, $recordId, $calculated['items']);
        $this->syncShopOrderIfApplicable($this->pdo, $moduleName, $tableName, $recordId);
    }

    private function syncShopOrderIfApplicable(PDO $pdo, string $moduleName, string $tableName, int $recordId): void
    {
        if ($moduleName === 'orders' || str_ends_with($tableName, '_mod_orders_records')) {
            ($this->cmsOrderSync ?? CmsOrderWorkspaceSyncService::createFromPdo($pdo))
                ->syncCrmOrderStatusToShop($recordId, null);
        }
    }

    /**
     * @param list<FieldMetadata> $fields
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
