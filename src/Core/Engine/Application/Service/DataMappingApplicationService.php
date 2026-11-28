<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\DataMappingRepositoryInterface;

final readonly class DataMappingApplicationService
{
    public function __construct(
        private DataMappingRepositoryInterface $mappingRepo
    ) {
    }

    /**
     * Retrieves all configured data mappings.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllMappings(): array
    {
        return $this->mappingRepo->findAll();
    }

    /**
     * Retrieves mapping configuration for specific source and target modules.
     *
     * @return array<string, mixed>|null
     */
    public function getMapping(int $sourceModuleId, int $targetModuleId): ?array
    {
        return $this->mappingRepo->findMapping($sourceModuleId, $targetModuleId);
    }

    /**
     * Saves or updates a data mapping configuration.
     *
     * @param array<string, mixed> $data
     */
    public function saveMapping(array $data): int
    {
        return $this->mappingRepo->save($data);
    }

    /**
     * Checks if inventory items should be copied according to mapping configuration.
     */
    public function shouldCopyInventory(int $sourceModuleId, int $targetModuleId): bool
    {
        $mapping = $this->mappingRepo->findMapping($sourceModuleId, $targetModuleId);
        if (!is_array($mapping)) {
            return false;
        }
        if (!empty($mapping['copy_inventory_items'])) {
            return true;
        }

        return is_array($mapping['mapping_rules'] ?? null)
            && !empty($mapping['mapping_rules']['copy_inventory_items']);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaultTargetValues(int $sourceModuleId, int $targetModuleId): array
    {
        $mapping = $this->mappingRepo->findMapping($sourceModuleId, $targetModuleId);
        if (!is_array($mapping)) {
            return [];
        }

        return is_array($mapping['default_target_values'] ?? null) ? $mapping['default_target_values'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSourcePostUpdate(int $sourceModuleId, int $targetModuleId): array
    {
        $mapping = $this->mappingRepo->findMapping($sourceModuleId, $targetModuleId);
        if (!is_array($mapping)) {
            return [];
        }

        return is_array($mapping['source_post_update'] ?? null) ? $mapping['source_post_update'] : [];
    }

    /**
     * Maps data from a source record to a format ready for the target module.
     *
     * @param array<string, mixed> $sourceRecord
     * @return array<string, mixed>
     */
    public function mapRecordData(int $sourceModuleId, int $targetModuleId, array $sourceRecord): array
    {
        $mapping = $this->mappingRepo->findMapping($sourceModuleId, $targetModuleId);
        if (!is_array($mapping)) {
            return [];
        }

        $mappedData = is_array($mapping['default_target_values'] ?? null)
            ? $mapping['default_target_values']
            : [];
        $rawRules = $mapping['mapping_rules'] ?? null;
        $rules = is_array($rawRules) ? ($rawRules['fields'] ?? $rawRules) : [];
        if (!is_array($rules)) {
            return $mappedData;
        }

        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $this->applySingleRule($mappedData, $rule, $sourceRecord);
        }

        return $mappedData;
    }

    /**
     * @param array<string, mixed> $mappedData
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $sourceRecord
     */
    private function applySingleRule(array &$mappedData, array $rule, array $sourceRecord): void
    {
        $sourceField = $rule['source_field'] ?? null;
        $targetField = $rule['target_field'] ?? null;
        $type = (string) ($rule['type'] ?? 'copy');
        if (!is_string($targetField) || $targetField === '') {
            return;
        }

        if ($type === 'copy' && is_string($sourceField) && array_key_exists($sourceField, $sourceRecord)) {
            if ($sourceRecord[$sourceField] !== null) {
                $mappedData[$targetField] = $sourceRecord[$sourceField];
            }
        } elseif ($type === 'static' && isset($rule['static_value'])) {
            $mappedData[$targetField] = $rule['static_value'];
        }
    }
}
