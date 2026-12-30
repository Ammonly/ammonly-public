<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Engine\Application\Transformer\{PolymorphicRelationTransformer, TagsTransformer};
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext};
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Handles polymorphic foreign key column synchronization, dedicated per-module `_relations` persistence,
 * and work time duration calculations across all modules possessing `UIType 7008` fields.
 */
final readonly class UniversalPolymorphicRelationService
{
    private const array DEFAULT_POLYMORPHIC_KEYS = [
        'organizations', 'related_party_ref', 'contact_ref', 'process_ref',
        'subprocess_ref', 'relation_ref', 'catalog_item_ref', 'sales_document_ref',
    ];

    private PolymorphicRelationManager $relationManager;

    public function __construct(
        ?PolymorphicRelationManager $relationManager = null,
        private ?PermissionContext $activeContext = null,
    ) {
        $this->relationManager = $relationManager ?? new PolymorphicRelationManager();
    }

    public function withPermissionContext(?PermissionContext $context): self
    {
        return new self($this->relationManager, $context);
    }

    /**
     * Automatically synchronizes integer foreign key columns from polymorphic reference values.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $snapshot
     */
    public function synchronizePolymorphicColumns(
        string $moduleName,
        array &$data,
        array $snapshot = [],
    ): void {
        if (ModuleMetadata::matchesBootstrapCapability($moduleName, 'catalog_item_ref')) {
            $this->syncCatalogItemRef($data);
            return;
        }

        if (!ModuleMetadata::matchesBootstrapCapability($moduleName, 'activity_polymorphic')) {
            return;
        }

        $this->syncRelatedPartyAndContactRef($data);
        $this->syncProcessRef($data);
        $this->syncSubprocessRef($data);

        if (ModuleMetadata::matchesBootstrapCapability($moduleName, 'duration_autocalc')) {
            $this->autoCalculateWorkTimeDuration($data, $snapshot);
        }
    }

    /**
     * Persists all `UIType 7008` polymorphic relations into the module's dedicated `{table}_relations`
     * table and synchronizes integer record-tag links (`{prefix}mod_{module}_tags`).
     *
     * @param array<string, mixed>            $data
     * @param array<int, FieldMetadata>|null  $preloadedFields
     */
    public function persistPolymorphicRelations(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        array $data,
        MetadataRepositoryInterface $metadata,
        ?array $preloadedFields = null,
        ?ModuleMetadata $preloadedModule = null,
    ): void {
        [$srcName, $srcTable] = $preloadedModule !== null
            ? [$preloadedModule->name, $preloadedModule->tableName]
            : $this->resolveSourceModuleIdentity($sourceModuleId, $metadata);
        $this->syncRecordTagsFromPayload(
            $pdo,
            $sourceModuleId,
            $sourceRecordId,
            $data,
            $srcTable,
            $this->activeContext
        );
        $srcScope = ['module_name' => $srcName, 'records_table' => $srcTable];
        $polyKeys = $this->discoverPolymorphicFieldKeys($sourceModuleId, $metadata, $preloadedFields);

        foreach ($polyKeys as $key) {
            if (array_key_exists($key, $data)) {
                $this->persistSinglePolymorphicKey(
                    $pdo,
                    $sourceModuleId,
                    $sourceRecordId,
                    $key,
                    $data[$key],
                    $metadata,
                    $srcScope
                );
            }
        }
    }

    /**
     * Removes all polymorphic relations and tag links for a deleted record.
     */
    public function removePolymorphicRelations(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        ?MetadataRepositoryInterface $metadata = null,
        ?PermissionContext $context = null,
    ): void {
        [$srcName, $srcTable] = $metadata !== null
            ? $this->resolveSourceModuleIdentity($sourceModuleId, $metadata)
            : [null, null];
        $this->relationManager->removeAllForRecord(
            $pdo,
            $sourceModuleId,
            $sourceRecordId,
            null,
            $srcName,
            $srcTable
        );
        $effCtx = $context ?? $this->activeContext;
        if ($sourceModuleId > 0 && $sourceRecordId > 0 && $effCtx !== null) {
            try {
                $prefix = self::resolveTagTierPrefix($srcTable);
                (new TagCatalogService($pdo, $prefix))->syncRecordTags(
                    $sourceModuleId,
                    $sourceRecordId,
                    [],
                    $effCtx->actorUserId > 0 ? $effCtx->actorUserId : 1,
                    $effCtx
                );
            } catch (Exception $e) {
                error_log('[UniversalPolymorphicRelationService] unlinkRecordTags error: ' . $e->getMessage());
            }
        }
    }

    /** @return array{0: string|null, 1: string|null} */
    private function resolveSourceModuleIdentity(int $sourceModuleId, MetadataRepositoryInterface $metadata): array
    {
        if ($sourceModuleId <= 0) {
            return [null, null];
        }
        try {
            $mod = $metadata->findModuleById($sourceModuleId);

            return [$mod->name, $mod->tableName];
        } catch (Exception) {
            return [null, null];
        }
    }

    /**
     * @param array<int, FieldMetadata>|null $preloadedFields
     * @return list<string>
     */
    private function discoverPolymorphicFieldKeys(
        int $sourceModuleId,
        MetadataRepositoryInterface $metadata,
        ?array $preloadedFields = null,
    ): array {
        $keys = self::DEFAULT_POLYMORPHIC_KEYS;
        if ($sourceModuleId <= 0 && $preloadedFields === null) {
            return $keys;
        }
        try {
            $fields = $preloadedFields ?? $metadata->findFields($sourceModuleId);
            foreach ($fields as $field) {
                if (
                    $field instanceof FieldMetadata
                    && in_array($field->uitypeName, ['relation_polymorphic', '7008'], true)
                    && !in_array($field->fieldKey, $keys, true)
                ) {
                    $keys[] = $field->fieldKey;
                }
            }
        } catch (Exception $e) {
            error_log('[UniversalPolymorphicRelationService] discoverPolymorphicFieldKeys: ' . $e->getMessage());
        }

        return $keys;
    }

    /** @param array<string, mixed> $data */
    private function syncRecordTagsFromPayload(
        PDO $pdo,
        int $sourceModuleId,
        int $sourceRecordId,
        array $data,
        ?string $srcTable = null,
        ?PermissionContext $context = null,
    ): void {
        if (!array_key_exists('tags', $data) || $sourceModuleId <= 0 || $sourceRecordId <= 0 || $context === null) {
            return;
        }

        try {
            $tagSvc = new TagCatalogService($pdo, self::resolveTagTierPrefix($srcTable));
            $labels = (new TagsTransformer())->parseList($data['tags']);
            $actorId = (int) ($data['created_by'] ?? ($data['owner'] ?? $context->actorUserId));
            $tagSvc->syncRecordTags(
                $sourceModuleId,
                $sourceRecordId,
                $labels,
                $actorId > 0 ? $actorId : 1,
                $context
            );
        } catch (Exception $e) {
            error_log('[UniversalPolymorphicRelationService] syncRecordTags error: ' . $e->getMessage());
        }
    }

    private static function resolveTagTierPrefix(?string $srcTable): ?string
    {
        if ($srcTable === null || $srcTable === '') {
            return null;
        }
        $extracted = TierRegistry::extractTablePrefix(strtolower($srcTable));

        return $extracted !== '' ? $extracted : null;
    }

    /**
     * @param array{module_name: string|null, records_table: string|null} $srcScope
     */
    private function persistSinglePolymorphicKey(
        PDO $pdo, int $sourceModuleId, int $sourceRecordId, string $key,
        mixed $raw, MetadataRepositoryInterface $metadata, array $srcScope,
    ): void {
        $parsed = ($raw === null || $raw === '') ? null : PolymorphicRelationTransformer::parse($raw);
        if ($parsed === null || $parsed['module'] === '' || $parsed['id'] <= 0) {
            $this->relationManager->removeRelation(
                $pdo, $sourceModuleId, $sourceRecordId, $key, null,
                $srcScope['module_name'], $srcScope['records_table']
            );
            return;
        }
        try {
            $targetMod = $metadata->findModule($parsed['module']);
            $this->relationManager->saveRelation(
                $pdo, $sourceModuleId, $sourceRecordId, $key, $targetMod->id, $parsed['id'], $srcScope
            );
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * Synchronizes party (`company_id`, `partner_id`) and contact (`contact_id`) independently
     * when `contact_ref` is present so selecting a contact never overwrites the linked company.
     *
     * @param array<string, mixed> $data
     */
    private function syncRelatedPartyAndContactRef(array &$data): void
    {
        $hasContactRef = array_key_exists('contact_ref', $data);
        if (array_key_exists('related_party_ref', $data)) {
            $parsed = PolymorphicRelationTransformer::parse($data['related_party_ref'] ?? null);
            $data['company_id'] = $this->resolveRefId($parsed, 'companies');
            $data['partner_id'] = $this->resolveRefId($parsed, 'partners');
            if (!$hasContactRef) {
                $data['contact_id'] = $this->resolveRefId($parsed, 'contacts');
            }
        }
        if ($hasContactRef) {
            $parsedContact = PolymorphicRelationTransformer::parse($data['contact_ref'] ?? null);
            $data['contact_id'] = $this->resolveRefId($parsedContact, 'contacts');
        }
    }

    /** @param array<string, mixed> $data */
    private function syncProcessRef(array &$data): void
    {
        if (!array_key_exists('process_ref', $data)) {
            return;
        }

        $parsed = PolymorphicRelationTransformer::parse($data['process_ref'] ?? null);
        $data['project_id'] = $this->resolveRefId($parsed, 'projects');
        $data['contract_id'] = $this->resolveRefId($parsed, 'contracts');
    }

    /** @param array<string, mixed> $data */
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

    /** @param array<string, mixed> $data */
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

    /** @param array{module: string, id: int}|null $parsed */
    private function resolveRefId(?array $parsed, string $expectedModule): ?int
    {
        return ($parsed !== null && $parsed['module'] === $expectedModule) ? $parsed['id'] : null;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $snapshot
     */
    private function autoCalculateWorkTimeDuration(array &$data, array $snapshot = []): void
    {
        $startDate = $data['start_date'] ?? $snapshot['start_date'] ?? null;
        $endDate = $data['end_date'] ?? $snapshot['end_date'] ?? null;
        if (empty($startDate) || empty($endDate)) {
            return;
        }

        $startTs = strtotime((string) $startDate);
        $endTs = strtotime((string) $endDate);
        if ($startTs <= 0 || $endTs < $startTs) {
            $data['duration_minutes'] = 0;
            $data['duration_hours'] = 0.00;
            return;
        }

        $rawAllDay = $data['is_all_day'] ?? $snapshot['is_all_day'] ?? false;
        $isAllDay = $rawAllDay === true || $rawAllDay === 1 || $rawAllDay === '1';
        if ($isAllDay) {
            $diffDays = max(1, (int) ceil(($endTs - $startTs) / 86400));
            $data['duration_hours'] = round($diffDays * 8.00, 2);
            $data['duration_minutes'] = (int) ($data['duration_hours'] * 60);
        } else {
            $diffMins = (int) round(($endTs - $startTs) / 60);
            $data['duration_minutes'] = max(0, $diffMins);
            $data['duration_hours'] = round($data['duration_minutes'] / 60, 2);
        }

        $hourlyRate = $data['hourly_rate'] ?? $snapshot['hourly_rate'] ?? null;
        $rawBillable = $data['is_billable'] ?? $snapshot['is_billable'] ?? true;
        $isBillable = $rawBillable === true || $rawBillable === 1 || $rawBillable === '1';
        if ($hourlyRate !== null && is_numeric($hourlyRate)) {
            $rate = (float) $hourlyRate;
            $data['total_amount'] = ($isBillable && $rate > 0)
                ? round($data['duration_hours'] * $rate, 2)
                : 0.00;
        }
    }
}
