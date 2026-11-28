<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use PDO;
use Exception;

/**
 * Handles polymorphic foreign key column synchronization, dedicated relation persistence,
 * and work time duration calculations.
 */
final readonly class UniversalPolymorphicRelationService
{
    private PolymorphicRelationManager $relationManager;

    /**
     * UniversalPolymorphicRelationService constructor.
     */
    public function __construct(
        ?PolymorphicRelationManager $relationManager = null
    ) {
        $this->relationManager = $relationManager ?? new PolymorphicRelationManager();
    }

    /**
     * Automatically synchronizes integer foreign key columns from polymorphic reference values.
     *
     * @param string               $moduleName Active module name.
     * @param array<string, mixed> $data       Writable field data to synchronize.
     * @param array<string, mixed> $snapshot   Existing record snapshot for updates.
     */
    public function synchronizePolymorphicColumns(
        string $moduleName,
        array &$data,
        array $snapshot = []
    ): void {
        if (ModuleMetadata::matchesBootstrapCapability($moduleName, 'catalog_item_ref')) {
            $this->syncCatalogItemRef($data);
            return;
        }

        if (!ModuleMetadata::matchesBootstrapCapability($moduleName, 'activity_polymorphic')) {
            return;
        }

        $this->syncRelatedPartyRef($data);
        $this->syncProcessRef($data);
        $this->syncSubprocessRef($data);

        if (ModuleMetadata::matchesBootstrapCapability($moduleName, 'duration_autocalc')) {
            $this->autoCalculateWorkTimeDuration($data, $snapshot);
        }
    }

    /**
     * Persists polymorphic relations and integer record-tag links (`{prefix}mod_{module}_tags`).
     *
     * @param PDO                         $pdo            Database connection.
     * @param int                         $sourceModuleId Source module ID.
     * @param int                         $sourceRecordId Source record ID.
     * @param array<string, mixed>        $data           Field values payload.
     * @param MetadataRepositoryInterface $metadata       Metadata repository.
     */
    public function persistPolymorphicRelations(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        array $data,
        MetadataRepositoryInterface $metadata
    ): void {
        $this->syncRecordTagsFromPayload($pdo, $sourceModuleId, $sourceRecordId, $data);

        $keys = [
            'organizations', 'related_party_ref', 'process_ref',
            'subprocess_ref', 'relation_ref', 'catalog_item_ref', 'sales_document_ref',
        ];
        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $this->persistSinglePolymorphicKey(
                    $pdo, $sourceModuleId, $sourceRecordId, $key, $data[$key], $metadata
                );
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function syncRecordTagsFromPayload(PDO $pdo, int $sourceModuleId, int $sourceRecordId, array $data): void
    {
        if (!array_key_exists('tags', $data) || $sourceModuleId <= 0 || $sourceRecordId <= 0) {
            return;
        }

        try {
            $tagSvc = new TagCatalogService($pdo);
            $labels = (new \App\Core\Engine\Application\Transformer\TagsTransformer())->parseList($data['tags']);
            $actorId = (int) ($data['created_by'] ?? ($data['owner'] ?? 1));
            $tagSvc->syncRecordTags($sourceModuleId, $sourceRecordId, $labels, $actorId > 0 ? $actorId : 1);
        } catch (Exception $e) {
            error_log('[UniversalPolymorphicRelationService] syncRecordTags error: ' . $e->getMessage());
        }
    }

    private function persistSinglePolymorphicKey(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        string $key,
        mixed $raw,
        MetadataRepositoryInterface $metadata
    ): void {
        $parsed = ($raw === null || $raw === '') ? null : PolymorphicRelationTransformer::parse($raw);
        if ($parsed === null || $parsed['module'] === '' || $parsed['id'] <= 0) {
            $this->relationManager->removeRelation($pdo, $sourceModuleId, $sourceRecordId, $key);
            return;
        }

        try {
            $targetMod = $metadata->findModule($parsed['module']);
            $this->relationManager->saveRelation(
                $pdo,
                $sourceModuleId,
                $sourceRecordId,
                $key,
                $targetMod->id,
                $parsed['id']
            );
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Removes all polymorphic relations for a deleted record.
     *
     * @param PDO $pdo            Database connection.
     * @param int $sourceModuleId Source module ID.
     * @param int $sourceRecordId Source record ID.
     */
    public function removePolymorphicRelations(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId
    ): void {
        $this->relationManager->removeAllForRecord($pdo, $sourceModuleId, $sourceRecordId);
        if ($sourceModuleId > 0 && $sourceRecordId > 0) {
            try {
                (new TagCatalogService($pdo))->syncRecordTags($sourceModuleId, $sourceRecordId, []);
            } catch (Exception $e) {
                error_log('[UniversalPolymorphicRelationService] unlinkRecordTags error: ' . $e->getMessage());
            }
        }
    }
    /**
     * Synchronizes related party foreign keys (company, partner, contact).
     *
     * @param array<string, mixed> $data Field data.
     */
    private function syncRelatedPartyRef(array &$data): void
    {
        if (!array_key_exists('related_party_ref', $data)) {
            return;
        }

        $parsed = PolymorphicRelationTransformer::parse($data['related_party_ref'] ?? null);
        $data['company_id'] = $this->resolveRefId($parsed, 'companies');
        $data['partner_id'] = $this->resolveRefId($parsed, 'partners');
        $data['contact_id'] = $this->resolveRefId($parsed, 'contacts');
    }

    /**
     * Synchronizes process foreign keys (project, contract).
     *
     * @param array<string, mixed> $data Field data.
     */
    private function syncProcessRef(array &$data): void
    {
        if (!array_key_exists('process_ref', $data)) {
            return;
        }

        $parsed = PolymorphicRelationTransformer::parse($data['process_ref'] ?? null);
        $data['project_id'] = $this->resolveRefId($parsed, 'projects');
        $data['contract_id'] = $this->resolveRefId($parsed, 'contracts');
    }

    /**
     * Synchronizes subprocess foreign keys (ticket, task, stage).
     *
     * @param array<string, mixed> $data Field data.
     */
    private function syncSubprocessRef(array &$data): void
    {
        if (!array_key_exists('subprocess_ref', $data)) {
            return;
        }

        $parsed = PolymorphicRelationTransformer::parse($data['subprocess_ref'] ?? null);
        $data['ticket_id'] = $this->resolveRefId($parsed, 'tickets');
        $data['task_id'] = $this->resolveRefId($parsed, 'project_tasks');
        $data['stage_id'] = $this->resolveRefId($parsed, 'project_stages');
    }

    /**
     * Synchronizes sold item catalog foreign keys (`product_id`, `service_id`, `digital_id`) and `item_type`.
     *
     * @param array<string, mixed> $data Field data.
     */
    private function syncCatalogItemRef(array &$data): void
    {
        if (array_key_exists('catalog_item_ref', $data)) {
            $parsed = PolymorphicRelationTransformer::parse($data['catalog_item_ref'] ?? null);
            $data['product_id'] = $this->resolveRefId($parsed, 'products');
            $data['service_id'] = $this->resolveRefId($parsed, 'services');
            $data['digital_id'] = $this->resolveRefId($parsed, 'digitals');
            if ($parsed !== null) {
                $data['item_type'] = match ($parsed['module']) {
                    'services' => 'service',
                    'digitals' => 'digital',
                    default    => 'product',
                };
            }
            return;
        }

        if (!empty($data['digital_id']) && is_numeric($data['digital_id'])) {
            $data['catalog_item_ref'] = 'digitals:' . (int) $data['digital_id'];
            $data['item_type'] ??= 'digital';
        } elseif (!empty($data['service_id']) && is_numeric($data['service_id'])) {
            $data['catalog_item_ref'] = 'services:' . (int) $data['service_id'];
            $data['item_type'] ??= 'service';
        } elseif (!empty($data['product_id']) && is_numeric($data['product_id'])) {
            $data['catalog_item_ref'] = 'products:' . (int) $data['product_id'];
            $data['item_type'] ??= 'product';
        }
    }

    /**
     * Resolves integer ID if parsed reference matches the expected module.
     *
     * @param array{module: string, id: int}|null $parsed         Parsed reference.
     * @param string                              $expectedModule Machine name of expected target module.
     * @return int|null Record ID or null.
     */
    private function resolveRefId(?array $parsed, string $expectedModule): ?int
    {
        if ($parsed !== null && $parsed['module'] === $expectedModule) {
            return $parsed['id'];
        }

        return null;
    }

    /**
     * Automatically calculates duration and billing amount for work_time records.
     *
     * @param array<string, mixed> $data     Work time data payload.
     * @param array<string, mixed> $snapshot Existing record snapshot (for partial update).
     */
    private function autoCalculateWorkTimeDuration(array &$data, array $snapshot = []): void
    {
        $startDate = $data['start_date'] ?? $snapshot['start_date'] ?? null;
        $endDate   = $data['end_date'] ?? $snapshot['end_date'] ?? null;
        if (empty($startDate) || empty($endDate)) {
            return;
        }

        $startTs = strtotime((string) $startDate);
        $endTs   = strtotime((string) $endDate);
        if ($startTs <= 0 || $endTs < $startTs) {
            $data['duration_minutes'] = 0;
            $data['duration_hours']   = 0.00;
            return;
        }

        $rawAllDay = $data['is_all_day'] ?? $snapshot['is_all_day'] ?? false;
        $isAllDay  = $rawAllDay === true || $rawAllDay === 1 || $rawAllDay === '1';

        if ($isAllDay) {
            $diffDays = max(1, (int) ceil(($endTs - $startTs) / 86400));
            $data['duration_hours']   = round($diffDays * 8.00, 2);
            $data['duration_minutes'] = (int) ($data['duration_hours'] * 60);
        } else {
            $diffMins = (int) round(($endTs - $startTs) / 60);
            $data['duration_minutes'] = max(0, $diffMins);
            $data['duration_hours']   = round($data['duration_minutes'] / 60, 2);
        }

        $hourlyRate  = $data['hourly_rate'] ?? $snapshot['hourly_rate'] ?? null;
        $rawBillable = $data['is_billable'] ?? $snapshot['is_billable'] ?? true;
        $isBillable  = $rawBillable === true || $rawBillable === 1 || $rawBillable === '1';

        if ($hourlyRate !== null && is_numeric($hourlyRate)) {
            $rate = (float) $hourlyRate;
            $data['total_amount'] = ($isBillable && $rate > 0)
                ? round($data['duration_hours'] * $rate, 2)
                : 0.00;
        }
    }
}
