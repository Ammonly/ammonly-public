<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use PDO;

/**
 * Evaluates `#1061 sync_profiles` declarative field mappings (`source_field -> target_field`,
 * `picklist_map`, `static` rules) and `filter_criteria` JSON for CRM -> Helpdesk replication.
 */
final readonly class HelpdeskDeclarativeFieldMapper
{
    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    /**
     * @return list<array{
     *     source_field: string,
     *     target_field: string,
     *     field_direction: string,
     *     transformation_type: string,
     *     transform_rule: ?string,
     *     picklist_map: array<string, string>
     * }>
     */
    public function resolveFieldMappings(string $moduleName): array
    {
        return SqlDeclarativeSyncProfileReader::getFieldMappings(
            'crm',
            'helpdesk',
            $moduleName,
            $moduleName,
            $this->pdo
        );
    }

    /** @return array<string, mixed> */
    public function resolveFilterCriteria(string $moduleName): array
    {
        return SqlDeclarativeSyncProfileReader::getFilterCriteria(
            'crm',
            'helpdesk',
            $moduleName,
            $moduleName,
            $this->pdo
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $filterCriteria
     */
    public function matchesFilterCriteria(string $moduleName, array $row, array $filterCriteria): bool
    {
        if (
            !empty($filterCriteria['require_sync_flag'])
            && array_key_exists('is_sync_enabled', $row)
            && (int) $row['is_sync_enabled'] !== 1
        ) {
            return false;
        }
        if (
            $moduleName === 'comments'
            && !empty($filterCriteria['exclude_internal_comments'])
            && !empty($row['is_internal'])
        ) {
            return false;
        }

        return $this->matchesAttributeFilters($row, $filterCriteria);
    }

    /**
     * @param array<string, mixed>       $row
     * @param list<array<string, mixed>> $mappings
     * @param list<string>               $targetColumns
     * @return array<string, mixed>
     */
    public function mapRowToTargetPayload(array $row, array $mappings, array $targetColumns): array
    {
        $payload = [];
        foreach ($mappings as $m) {
            $srcField = (string) ($m['source_field'] ?? '');
            $dstField = (string) ($m['target_field'] ?? '');
            $targetKey = $dstField !== '' ? $dstField : $srcField;
            if ($targetKey === '' || !in_array($targetKey, $targetColumns, true)) {
                continue;
            }
            $type = (string) ($m['transformation_type'] ?? 'direct');
            if ($type === 'static') {
                $payload[$targetKey] = $this->resolveStaticValue((string) ($m['transform_rule'] ?? ''));
                continue;
            }
            if (!array_key_exists($srcField, $row)) {
                continue;
            }
            $payload[$targetKey] = $this->transformFieldValue(
                $row[$srcField],
                $type,
                is_array($m['picklist_map'] ?? null) ? $m['picklist_map'] : []
            );
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $filterCriteria
     */
    private function matchesAttributeFilters(array $row, array $filterCriteria): bool
    {
        $reservedKeys = ['require_sync_flag', 'exclude_internal_comments', 'where'];
        foreach ($filterCriteria as $col => $expected) {
            if (in_array((string) $col, $reservedKeys, true) || !array_key_exists((string) $col, $row)) {
                continue;
            }
            if (!$this->matchesSingleValue($row[(string) $col], $expected)) {
                return false;
            }
        }

        return true;
    }

    private function matchesSingleValue(mixed $actual, mixed $expected): bool
    {
        return match (true) {
            is_bool($expected)  => (!empty($actual)) === $expected,
            is_int($expected)   => (int) $actual === $expected,
            is_array($expected) => in_array((string) $actual, array_map('strval', $expected), true),
            is_scalar($expected) => (string) $actual === (string) $expected,
            default             => true,
        };
    }

    /** @param array<string, string> $picklistMap */
    private function transformFieldValue(mixed $value, string $type, array $picklistMap): mixed
    {
        if ($type !== 'picklist_map' || !is_scalar($value) || $picklistMap === []) {
            return $value;
        }
        $rawKey = trim((string) $value);
        $lowerKey = strtolower($rawKey);

        return $picklistMap[$rawKey] ?? ($picklistMap[$lowerKey] ?? $value);
    }

    private function resolveStaticValue(string $rule): mixed
    {
        $trimmed = trim($rule);
        if ($trimmed === '') {
            return '';
        }
        $decoded = json_decode($trimmed, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $trimmed;
    }
}
