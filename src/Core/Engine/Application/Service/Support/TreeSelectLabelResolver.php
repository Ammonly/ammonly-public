<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;
use PDOException;

/**
 * Resolves human-readable category/node labels for `tree_select` (`6009`) fields
 * from `FieldMetadata::$filterOptions` and `{prefix}core_tree_nodes`.
 *
 * @package App\Core\Engine\Application\Service\Support
 */
final class TreeSelectLabelResolver implements ResettableCacheInterface
{
    /** @var array<string, array<string, string>> */
    private static array $nodeMapCache = [];

    public static function resetMemoryState(): void
    {
        self::$nodeMapCache = [];
    }

    /**
     * Batch-enriches `tree_select` fields on record rows with comma-joined human-readable labels.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $fields
     * @return list<array<string, mixed>>
     */
    public function batchEnrich(
        PDO $pdo,
        array $rows,
        array $fields,
        string $explicitPrefix = '',
        ?MetadataRepositoryInterface $metadata = null,
    ): array {
        foreach ($rows as &$row) {
            foreach ($fields as $field) {
                $raw = $row[$field->fieldKey] ?? null;
                $labels = self::resolveLabels($pdo, $field, $raw, $metadata, $explicitPrefix);
                if ($labels !== []) {
                    $row[$field->fieldKey] = implode(', ', $labels);
                }
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @return list<string>
     */
    public static function resolveLabels(
        ?PDO $pdo,
        FieldMetadata $field,
        mixed $rawValue,
        ?MetadataRepositoryInterface $metadata = null,
        string $explicitPrefix = '',
    ): array {
        $codes = self::extractCodes($rawValue);
        if ($codes === []) {
            return [];
        }

        $optionLabels = [];
        self::collectOptionLabels($field->filterOptions, $optionLabels);

        $templateId = (int) (
            $field->filterOptions['tree_template_id']
            ?? $field->validationRules['tree_template_id']
            ?? 0
        );
        $dbLabels = $pdo !== null
            ? self::loadDbTreeNodesMap($pdo, $field->moduleId, $templateId, $metadata, $explicitPrefix)
            : [];

        $labels = [];
        foreach ($codes as $code) {
            $labels[] = $optionLabels[$code] ?? $dbLabels[$code] ?? $code;
        }

        return $labels;
    }

    /**
     * @return list<string>
     */
    public static function extractCodes(mixed $value): array
    {
        $raw = [];
        if (is_array($value)) {
            $raw = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && $trimmed !== '[]') {
                $decoded = json_decode($trimmed, true);
                $raw = is_array($decoded) ? $decoded : [$trimmed];
            }
        }

        $codes = [];
        foreach ($raw as $item) {
            if (is_scalar($item)) {
                $str = trim((string) $item);
                if ($str !== '' && !in_array($str, $codes, true)) {
                    $codes[] = $str;
                }
            }
        }

        return $codes;
    }

    /**
     * @param array<int|string, mixed> $options
     * @param array<string, string>    &$out
     */
    private static function collectOptionLabels(array $options, array &$out): void
    {
        foreach ($options as $k => $entry) {
            if (is_string($k) && in_array($k, ['tree_template_id', 'allowed_modules', 'config'], true)) {
                continue;
            }
            if (is_scalar($entry) && is_string($k) && $k !== '') {
                $out[$k] = (string) $entry;
            } elseif (is_array($entry)) {
                self::collectArrayOptionNode($entry, $out);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $entry
     * @param array<string, string>    &$out
     */
    private static function collectArrayOptionNode(array $entry, array &$out): void
    {
        $code = $entry['value'] ?? $entry['id'] ?? $entry['code'] ?? null;
        $label = $entry['name'] ?? $entry['label'] ?? $entry['text'] ?? null;
        if (is_scalar($code) && trim((string) $code) !== '' && is_scalar($label)) {
            $out[trim((string) $code)] = (string) $label;
        }
        if (is_array($entry['children'] ?? null)) {
            self::collectOptionLabels($entry['children'], $out);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function loadDbTreeNodesMap(
        PDO $pdo,
        int $moduleId,
        int $templateId,
        ?MetadataRepositoryInterface $metadata,
        string $explicitPrefix = '',
    ): array {
        $prefix = $explicitPrefix !== '' ? $explicitPrefix : self::resolvePrefix($pdo, $moduleId, $metadata);
        $cacheKey = spl_object_id($pdo) . ':' . $prefix . ':' . $templateId;
        if (isset(self::$nodeMapCache[$cacheKey])) {
            return self::$nodeMapCache[$cacheKey];
        }

        $table = $prefix . 'core_tree_nodes';
        $cols = SqlIdentifierValidator::isValid($table) ? SqlTableSchemaHelper::getTableColumns($pdo, $table) : [];
        $colKeys = array_keys($cols);
        $codeCols = array_values(array_intersect(['tree_value', 'code', 'node_code', 'value', 'id'], $colKeys));
        $labelCols = array_values(array_intersect(['label_pl', 'label', 'name', 'title'], $colKeys));
        if ($codeCols === [] || $labelCols === []) {
            self::$nodeMapCache[$cacheKey] = [];
            return [];
        }

        $map = self::queryTreeNodeRows($pdo, $table, $cols, $codeCols, $labelCols, $templateId);
        self::$nodeMapCache[$cacheKey] = $map;

        return $map;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $codeCols
     * @param list<string>         $labelCols
     * @return array<string, string>
     */
    private static function queryTreeNodeRows(
        PDO $pdo,
        string $table,
        array $cols,
        array $codeCols,
        array $labelCols,
        int $templateId,
    ): array {
        $select = array_unique([...$codeCols, ...$labelCols]);
        $quotedSelect = implode(', ', array_map(SqlIdentifierValidator::quote(...), $select));
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasTpl = $templateId > 0 && isset($cols['template_id']);
        $where = $hasTpl ? ' WHERE `template_id` = :tid' : '';
        $params = $hasTpl ? [':tid' => $templateId] : [];

        try {
            $stmt = $pdo->prepare("SELECT {$quotedSelect} FROM {$quotedTable}{$where}");
            $stmt->execute($params);
            return self::indexTreeRows($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], $codeCols, $labelCols);
        } catch (PDOException $e) {
            error_log('[TreeSelectLabelResolver] Query failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $codeCols
     * @param list<string>               $labelCols
     * @return array<string, string>
     */
    private static function indexTreeRows(array $rows, array $codeCols, array $labelCols): array
    {
        $map = [];
        foreach ($rows as $row) {
            $label = self::firstNonEmptyValue($row, $labelCols);
            if ($label === '') {
                continue;
            }
            foreach ($codeCols as $cc) {
                $code = isset($row[$cc]) ? trim((string) $row[$cc]) : '';
                if ($code !== '') {
                    $map[$code] = $label;
                }
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $cols
     */
    private static function firstNonEmptyValue(array $row, array $cols): string
    {
        foreach ($cols as $col) {
            if (!empty($row[$col])) {
                return trim((string) $row[$col]);
            }
        }

        return '';
    }

    private static function resolvePrefix(PDO $pdo, int $moduleId, ?MetadataRepositoryInterface $metadata): string
    {
        if ($metadata !== null && $moduleId > 0) {
            try {
                $mod = $metadata->findModuleById($moduleId);
                $pfx = TierRegistry::extractTablePrefix($mod->tableName);
                if ($pfx !== null) {
                    return $pfx;
                }
            } catch (Exception $e) {
                error_log('[TreeSelectLabelResolver] Prefix fallback: ' . $e->getMessage());
            }
        }

        return (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
    }
}
