<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Inventory\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Application\Service\InventoryCalculationService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException as AccessDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Inventory\Application\Service\InventoryRecordSynchronizer;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller for inventory line items operations.
 *
 * @package App\Modules\Inventory\Presentation\Api
 */
final readonly class InventoryItemsApiController
{
    use ApiResponseTrait;

    private const string ERR_PARENT_ACCESS_DENIED = 'Access denied to parent record.';
    private const string SETTING_DEFAULT_CURRENCY = 'default_currency';

    private InventoryRecordSynchronizer $recordSynchronizer;

    public function __construct(
        private InventoryApplicationService $inventoryService,
        private MetadataRepositoryInterface $metadataRepository,
        private InventoryCalculationService $calculationService,
        private Psr17Factory $psr17,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?RemoteInstanceEngineGatewayInterface $remoteGateway = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
        ?InventoryRecordSynchronizer $recordSynchronizer = null,
    ) {
        $this->recordSynchronizer = $recordSynchronizer ?? new InventoryRecordSynchronizer(
            $this->metadataRepository,
            $this->remoteGateway,
            null,
            $this->instanceContextManager,
            null,
            $this->permissionGuard
        );
    }

    /** Lists inventory line items for a given document record. */
    public function list(string $moduleName, int $recordId, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeInventory($ctx, $moduleName, $recordId, 'view');
        if ($denied !== null) {
            return $denied;
        }

        try {
            $remote = $this->resolveRemoteInstance();
            if ($remote !== null && $this->remoteGateway !== null) {
                $remoteData = $this->remoteGateway->fetchInventoryItems($remote, $moduleName, $recordId);
                $payload = $remoteData['data'] ?? $remoteData;
            } else {
                $module = $this->metadataRepository->findModule($moduleName);
                $payload = [
                    'module'    => $moduleName,
                    'record_id' => $recordId,
                    'fields'    => $this->inventoryService->getInventoryFields($module->id),
                    'items'     => $this->inventoryService->getRecordItems($module->id, $recordId, $ctx),
                ];
            }

            return $this->jsonSuccess($this->psr17, $payload);
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /** Recalculates line item values live without persisting to database. */
    public function calculate(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        $denied = $this->authorizeInventory($ctx, $moduleName, $recordId, 'view');
        if ($denied !== null) {
            return $denied;
        }

        try {
            $data = (new RequestValidationService())->extractSanitizedBody($request);
            $remote = $this->resolveRemoteInstance();
            if ($remote !== null && $this->remoteGateway !== null) {
                $remoteData = $this->remoteGateway->calculateInventoryItems($remote, $moduleName, $recordId, $data);
                $payload = $remoteData['data'] ?? $remoteData;
            } else {
                $rawItems = (isset($data['items']) && is_array($data['items'])) ? array_values($data['items']) : [];
                $baseCurr = RuntimeSettingResolver::getString(self::SETTING_DEFAULT_CURRENCY, null, null, 'PLN');
                $currencyCode = strtoupper((string) ($data['currency'] ?? $baseCurr));
                $rawRate = (float) ($data['exchange_rate'] ?? 1.0);
                $exchangeRate = $rawRate > 0.0 ? $rawRate : 1.0;
                $payload = $this->calculationService->calculateItemsSummary($rawItems, $currencyCode, $exchangeRate);
            }

            return $this->jsonSuccess($this->psr17, $payload);
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /** Saves line items to database for a document record and synchronizes parent header fields. */
    public function save(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        $action = $recordId > 0 ? 'edit' : 'create';
        $denied = $this->authorizeInventory($ctx, $moduleName, $recordId, $action);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $data = (new RequestValidationService())->extractSanitizedBody($request);
            $remote = $this->resolveRemoteInstance();
            $submittedItems = (isset($data['items']) && is_array($data['items'])) ? array_values($data['items']) : [];
            if ($remote !== null && $this->remoteGateway !== null) {
                $this->calculationService->assertValidLineItems(
                    $submittedItems,
                    $this->recordSynchronizer->resolveLineValidationRulesForModule($moduleName)
                );
                $remoteData = $this->remoteGateway->saveInventoryItems(
                    $remote,
                    $moduleName,
                    $recordId,
                    $data['items'] ?? $data
                );
                if ($recordId > 0) {
                    $this->recordSynchronizer->syncParentRecordFieldsRemote(
                        $remote,
                        $moduleName,
                        $recordId,
                        $data,
                        $ctx
                    );
                }
                $payload = $remoteData['data'] ?? $remoteData;
            } else {
                $payload = $this->saveLocalInventoryItems($moduleName, $recordId, $submittedItems, $data, $ctx);
            }

            return $this->jsonSuccess($this->psr17, $payload);
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * @param array<int, mixed> $submittedItems
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function saveLocalInventoryItems(
        string $moduleName,
        int $recordId,
        array $submittedItems,
        array $data,
        ?PermissionContext $ctx
    ): array {
        if (!$this->recordSynchronizer->hasRuleSource()) {
            $this->calculationService->assertValidLineItems($submittedItems);
        }
        $module = $this->metadataRepository->findModule($moduleName);
        if ($this->recordSynchronizer->hasRuleSource()) {
            $this->calculationService->assertValidLineItems(
                $submittedItems,
                $this->recordSynchronizer->loadLineValidationRules($module)
            );
        }
        $baseCurr = RuntimeSettingResolver::getString(self::SETTING_DEFAULT_CURRENCY, null, null, 'PLN');
        $currencyCode = strtoupper((string) ($data['currency'] ?? $baseCurr));
        $rawRate = (float) ($data['exchange_rate'] ?? 1.0);
        $exchangeRate = $rawRate > 0.0 ? $rawRate : 1.0;
        $calculated = $this->calculationService->calculateItemsSummary($submittedItems, $currencyCode, $exchangeRate);
        if ($recordId > 0) {
            $this->recordSynchronizer->persistSavedItems(
                $module,
                $moduleName,
                $recordId,
                $calculated['items'],
                $data,
                $this->inventoryService,
                $ctx
            );
        }

        return [
            'record_id' => $recordId,
            'module'    => $moduleName,
            'items'     => $calculated['items'],
            'summary'   => $calculated['summary'],
            'saved'     => true,
        ];
    }

    /** Deletes a specific inventory item by ID scoped strictly to its parent record_id and syncs totals. */
    public function delete(
        string $moduleName,
        int $recordId,
        int $itemId,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        $denied = $this->authorizeInventory($ctx, $moduleName, $recordId, 'edit');
        if ($denied !== null) {
            return $denied;
        }

        try {
            $module = $this->metadataRepository->findModule($moduleName);
            $deleted = $this->deleteLineItemScoped((int) $module->id, $recordId, $itemId, $ctx);
            if ($deleted) {
                $this->recordSynchronizer->syncAfterItemDeleted(
                    $module,
                    $recordId,
                    $this->inventoryService,
                    $this->calculationService,
                    $ctx
                );
            }

            return $this->jsonSuccess($this->psr17, [
                'record_id' => $recordId,
                'item_id'   => $itemId,
                'deleted'   => $deleted,
            ]);
        } catch (Exception $e) {
            return $this->handleException($e);
        }
    }

    private function deleteLineItemScoped(
        int $moduleId,
        int $recordId,
        int $itemId,
        ?PermissionContext $ctx = null
    ): bool {
        if ($recordId <= 0 || $itemId <= 0) {
            return false;
        }
        $recordItems = $this->inventoryService->getRecordItems($moduleId, $recordId, $ctx);
        $ownedIds = array_map('intval', array_column($recordItems, 'id'));

        return in_array($itemId, $ownedIds, true)
            && $this->inventoryService->deleteRecordItem($moduleId, $itemId, $recordId, $ctx);
    }

    private function resolveRemoteInstance(): ?\App\Core\Instance\Domain\Model\UserInstance
    {
        if ($this->instanceContextManager === null || !$this->instanceContextManager->isRemote()) {
            return null;
        }

        return $this->instanceContextManager->getActiveInstance();
    }

    private function authorizeInventory(
        ?PermissionContext $ctx,
        string $moduleName,
        int $recordId,
        string $action
    ): ?ResponseInterface {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, 'Authentication required.', 401);
        }
        $allowed = $this->permissionGuard !== null && ($action === 'view'
            ? $this->permissionGuard->canView($ctx, 'module', $moduleName)
            : $this->permissionGuard->canAction($ctx, $action, $moduleName));
        if (!$allowed) {
            return $this->jsonError($this->psr17, 'Access denied to inventory items.', 403);
        }

        return $recordId > 0
            ? $this->authorizeParentRecord($this->permissionGuard, $ctx, $moduleName, $recordId, $action)
            : null;
    }

    private function authorizeParentRecord(
        PermissionGuard $guard,
        PermissionContext $ctx,
        string $moduleName,
        int $recordId,
        string $action
    ): ?ResponseInterface {
        if ($this->crudService === null) {
            return $this->jsonError($this->psr17, self::ERR_PARENT_ACCESS_DENIED, 403);
        }
        try {
            $record = $this->crudService->read($moduleName, $recordId, $ctx);
            $op = $action === 'view' ? 'read' : 'edit';
            $isHidden = isset($record['special_access']) && (int) $record['special_access'] !== 1;

            return match (true) {
                $isHidden => $this->jsonError($this->psr17, 'Parent record not found.', 404),
                !$guard->canRecord($ctx, $record + ['module_name' => $moduleName], $op) => $this->jsonError(
                    $this->psr17,
                    self::ERR_PARENT_ACCESS_DENIED,
                    403
                ),
                default => null,
            };
        } catch (AccessDeniedException | RecordNotFoundException $e) {
            $isNotFound = $e instanceof RecordNotFoundException;
            $msg = $isNotFound ? 'Parent record not found.' : self::ERR_PARENT_ACCESS_DENIED;
            return $this->jsonError($this->psr17, $msg, $isNotFound ? 404 : 403);
        }
    }

    private function handleException(Exception $e): ResponseInterface
    {
        if ($e instanceof \InvalidArgumentException) {
            return $this->jsonError($this->psr17, $e->getMessage(), 422);
        }
        error_log('[InventoryItemsApiController] Operation failed: ' . $e->getMessage());
        return $this->jsonError($this->psr17, 'Inventory operation failed.', 400);
    }
}
