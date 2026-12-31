<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Event\RecordUpdatedEvent;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\StockPostingEngine;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\WarehouseDocumentModule;
use App\Modules\Workspace\Logistics\Warehouses\Domain\ValueObject\StockItemDelta;
use App\Modules\Workspace\Logistics\Warehouses\Infrastructure\Repository\SqlWarehouseStockRepository;
use PDO;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Universal CRUD lifecycle hook connecting all seven warehouse document modules (`151..157`)
 * and hierarchical warehouse cycle checks (`150`) to `StockPostingEngine`.
 */
final readonly class WarehouseDocumentCrudLifecycleHook implements RecordLifecycleHookInterface
{
    private const array DOC_PHASES = [
        'before_create', 'after_create', 'before_update', 'after_update', 'before_delete',
    ];

    public function __construct(
        private ?PDO $pdo = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        $norm = strtolower(trim($moduleName));
        if ($norm === 'warehouses' || CatalogStockItemType::tryFromNormalized($norm) !== null) {
            return in_array($phase, ['before_create', 'before_update'], true);
        }

        return WarehouseDocumentModule::isQuantitativeDocument($norm)
            && in_array($phase, self::DOC_PHASES, true);
    }

    public function handle(RecordLifecycleHookContext $hookContext): array
    {
        $payload = $hookContext->payload;
        $modName = strtolower(trim($hookContext->module->name));
        if ($modName === 'warehouses') {
            $this->assertWarehouseNotSelfParent($hookContext->recordId, $payload);
        } elseif (CatalogStockItemType::tryFromNormalized($modName) !== null) {
            $payload = $this->computeCatalogStockMinDiff($payload, $hookContext->snapshot);
        } else {
            $this->handleWarehouseDocumentLifecycle($modName, $payload, $hookContext);
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function handleWarehouseDocumentLifecycle(
        string $modName,
        array $payload,
        RecordLifecycleHookContext $hookContext,
    ): void {
        $docModule = WarehouseDocumentModule::tryFrom($modName);
        if ($docModule === null || $this->pdo === null) {
            return;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($hookContext->module->tableName))
            ?? AppTier::workspace()->prefix();
        $stockRepo = new SqlWarehouseStockRepository($this->pdo, $prefix);
        $engine = new StockPostingEngine($stockRepo);

        if (in_array($hookContext->phase, ['before_create', 'before_update', 'before_delete'], true)) {
            $engine->assertPrePersistInvariants($docModule, $hookContext->phase, $payload, $hookContext->snapshot);
        } else {
            $this->dispatchPostPersistStockTransition($engine, $stockRepo, $docModule, $hookContext);
        }
    }

    /**
     * @param array<string, mixed>      $payload
     * @param array<string, mixed>|null $snapshot
     * @return array<string, mixed>
     */
    private function computeCatalogStockMinDiff(array $payload, ?array $snapshot): array
    {
        if (
            $snapshot !== null
            && !array_key_exists('min_stock_level', $payload)
            && !array_key_exists('stock_quantity', $payload)
        ) {
            return $payload;
        }
        $qtyRaw = (string) ($payload['stock_quantity'] ?? $snapshot['stock_quantity'] ?? '0');
        $minRaw = (string) ($payload['min_stock_level'] ?? $snapshot['min_stock_level'] ?? '0');
        $diffUnits = StockItemDelta::toScaledUnits($qtyRaw) - StockItemDelta::toScaledUnits($minRaw);
        $payload['stock_min_diff'] = StockItemDelta::formatScaledUnits($diffUnits);

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function assertWarehouseNotSelfParent(?int $recordId, array $payload): void
    {
        $parentId = isset($payload['parent_id']) ? (int) $payload['parent_id'] : 0;
        if ($recordId !== null && $recordId > 0 && $parentId === $recordId) {
            throw new ValidationException([
                'parent_id' => 'A warehouse cannot select itself as its parent warehouse.',
            ]);
        }
    }

    private function dispatchPostPersistStockTransition(
        StockPostingEngine $engine,
        SqlWarehouseStockRepository $stockRepo,
        WarehouseDocumentModule $docModule,
        RecordLifecycleHookContext $hookContext,
    ): void {
        $recordId = (int) ($hookContext->recordId ?? 0);
        if ($recordId <= 0) {
            return;
        }
        $snap = $hookContext->snapshot;
        $payload = $hookContext->payload;
        $merged = $snap !== null ? array_merge($snap, $payload) : $payload;

        $fromStatus = $hookContext->phase === 'after_create'
            ? ''
            : strtolower(trim((string) ($snap['document_status_raw'] ?? $snap['document_status'] ?? 'draft')));
        $toStatus = strtolower(trim((string) ($merged['document_status'] ?? 'draft')));

        $engine->postStatusTransition($docModule, [
            'module_table'    => $hookContext->module->tableName,
            'record_id'       => $recordId,
            'warehouse_id'    => (int) ($merged['warehouse_id'] ?? 0),
            'document_number' => (string) ($merged['document_number'] ?? ''),
            'from_status'     => $fromStatus,
            'to_status'       => $toStatus,
            'actor_user_id'   => $hookContext->actorContext->actorUserId,
        ]);

        if ($this->eventDispatcher === null) {
            return;
        }
        foreach ($stockRepo->drainLastCatalogTransitions() as $transition) {
            $this->eventDispatcher->dispatch(new RecordUpdatedEvent(
                $transition['module'],
                $transition['item_id'],
                $transition['diff'],
                $hookContext->actorContext
            ));
        }
    }
}
