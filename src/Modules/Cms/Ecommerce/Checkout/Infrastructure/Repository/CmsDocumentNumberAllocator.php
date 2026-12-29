<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\NumberingPrefixCatalogHelper;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * Allocates and formats Tier 4 Shop document numbers (`ORD`, `CRT`, `INQ`, `RET`, `RMA`, `RFQ`, `LIC`)
 * honoring `prefix`, `postfix`, `pattern`, `leading_zeros`, `current_number`, and `step` in `s_core_prefix_records`.
 */
final class CmsDocumentNumberAllocator
{
    private const string DEFAULT_PATTERN = '{PREFIX}-{NUMBER}';

    public const array CMS_PREFIX_MODULE_IDS = [
        'orders'     => 123,
        'carts'      => 124,
        'inquiries'  => 129,
        'returns'    => 137,
        'complaints' => 138,
        'quotes'     => 139,
        'digitals'   => 140,
        'tickets'    => 142,
    ];

    public static function resolveDocumentPrefix(?PDO $pdo, string $entityKey): string
    {
        $cleanKey = strtolower(trim($entityKey));
        $defaults = SqlCmsShippingAndPaymentMethodRepository::loadDefaults()['prefixes'] ?? [];
        $fallback = is_array($defaults) && isset($defaults[$cleanKey])
            ? strtoupper(trim((string) $defaults[$cleanKey]))
            : 'DOC';
        $row = self::claimOrPeekPrefixRow($pdo, $cleanKey, false);
        $picked = strtoupper(rtrim(trim((string) ($row['prefix'] ?? $fallback)), '-_'));

        return $picked !== '' ? $picked : $fallback;
    }

    public static function allocateDocumentNumber(
        ?PDO $pdo,
        string $entityKey,
        ?int $fallbackNumber = null
    ): string {
        $row = self::claimOrPeekPrefixRow($pdo, $entityKey, true);
        if ($row !== null) {
            return NumberingPrefixCatalogHelper::formatCode(
                $row['prefix'],
                $row['pattern'],
                $row['leading_zeros'],
                $row['number'],
                $row['postfix']
            );
        }
        $prefix = self::resolveDocumentPrefix($pdo, $entityKey);
        if ($fallbackNumber !== null && $fallbackNumber > 0) {
            return NumberingPrefixCatalogHelper::formatCode($prefix, self::DEFAULT_PATTERN, 5, $fallbackNumber);
        }

        return $prefix . '-' . date('Ymd') . '-' . str_pad((string) random_int(1000, 999999), 6, '0', STR_PAD_LEFT);
    }

    public static function formatExistingDocumentNumber(?PDO $pdo, string $entityKey, int $recordId): string
    {
        $row = self::claimOrPeekPrefixRow($pdo, $entityKey, false);
        if ($row !== null) {
            return NumberingPrefixCatalogHelper::formatCode(
                $row['prefix'],
                $row['pattern'],
                $row['leading_zeros'],
                max(1, $recordId),
                $row['postfix']
            );
        }

        return NumberingPrefixCatalogHelper::formatCode(
            self::resolveDocumentPrefix($pdo, $entityKey),
            self::DEFAULT_PATTERN,
            5,
            max(1, $recordId)
        );
    }

    /**
     * @return array{prefix: string, postfix: string, pattern: string, leading_zeros: int, number: int}|null
     */
    private static function claimOrPeekPrefixRow(?PDO $pdo, string $entityKey, bool $increment): ?array
    {
        $moduleId = self::CMS_PREFIX_MODULE_IDS[strtolower(trim($entityKey))] ?? 0;
        if ($moduleId <= 0 || $pdo === null || !SqlModuleCatalogReader::isRealDriver($pdo)) {
            return null;
        }

        $prefixTable = CmsTierContext::tier()->coreTable('prefix_records');

        return self::queryTablePrefixRow($pdo, $prefixTable, $moduleId, $increment);
    }

    /**
     * @return array{prefix: string, postfix: string, pattern: string, leading_zeros: int, number: int}|null
     */
    private static function queryTablePrefixRow(PDO $pdo, string $table, int $moduleId, bool $increment): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['module_id'], $cols['prefix'])) {
            return null;
        }
        $sel = array_merge(
            ['`id`', '`prefix`'],
            array_map(
                static fn(string $c): string => "`{$c}`",
                array_values(array_intersect(
                    ['postfix', 'pattern', 'leading_zeros', 'current_number', 'step'],
                    array_keys($cols)
                ))
            )
        );
        $conds = ['`module_id` = :mid'];
        if (isset($cols['is_active'])) {
            $conds[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $conds[] = '`special_access` = 1';
        }
        $ownTx = $increment && !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $lockSuffix = ($increment && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql')
                ? ' FOR UPDATE'
                : '';
            $stmt = $pdo->prepare(
                'SELECT ' . implode(', ', $sel) . " FROM `{$table}` WHERE " . implode(' AND ', $conds)
                . ' ORDER BY `id` ASC LIMIT 1' . $lockSuffix
            );
            $stmt->execute([':mid' => $moduleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                if ($ownTx) {
                    $pdo->commit();
                }
                return null;
            }
            $result = self::advanceAndNormalizePrefixRow($pdo, $table, $cols, $row, $increment);
            if ($ownTx) {
                $pdo->commit();
            }

            return $result;
        } catch (\Exception $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $row
     * @return array{prefix: string, postfix: string, pattern: string, leading_zeros: int, number: int}
     */
    private static function advanceAndNormalizePrefixRow(
        PDO $pdo,
        string $table,
        array $cols,
        array $row,
        bool $increment
    ): array {
        $cur = max(1, (int) ($row['current_number'] ?? 1));
        $step = max(1, (int) ($row['step'] ?? 1));
        if ($increment && isset($cols['current_number'])) {
            $pdo->prepare("UPDATE `{$table}` SET `current_number` = :nxt WHERE `id` = :id")
                ->execute([':nxt' => $cur + $step, ':id' => (int) $row['id']]);
        }

        return [
            'prefix'        => trim((string) ($row['prefix'] ?? '')),
            'postfix'       => trim((string) ($row['postfix'] ?? '')),
            'pattern'       => trim((string) ($row['pattern'] ?? self::DEFAULT_PATTERN)),
            'leading_zeros' => max(0, (int) ($row['leading_zeros'] ?? 5)),
            'number'        => $cur,
        ];
    }
}
