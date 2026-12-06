<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Resolves the canonical `#19` picklist machine name linked to a module field
 * via `{prefix}core_field_records.picklist_id -> {prefix}core_picklist_records.name`.
 *
 * @package App\Core\Engine\Infrastructure\Metadata
 */
final class SqlFieldPicklistNameResolver
{

    public static function resolvePicklistName(
        ?PDO $pdo,
        string $moduleName,
        string $fieldKey,
        ?string $prefixOverride = null,
    ): ?string {
        $effectivePdo = $pdo ?? SqlModuleCatalogReader::resolveEffectivePdo();
        $cleanMod = trim($moduleName);
        $cleanField = trim($fieldKey);
        if ($effectivePdo === null
            || $cleanMod === ''
            || $cleanField === ''
            || !SqlModuleCatalogReader::isRealDriver($effectivePdo)
        ) {
            return null;
        }

        $prefixes = self::buildPrefixOrder($prefixOverride);
        $picklistId = self::queryFieldPicklistId($effectivePdo, $prefixes, $cleanMod, $cleanField);

        return $picklistId > 0 ? self::queryPicklistNameById($effectivePdo, $prefixes, $picklistId) : null;
    }

    /**
     * @param list<string> $prefixes
     */
    private static function queryFieldPicklistId(PDO $pdo, array $prefixes, string $mod, string $field): int
    {
        foreach ($prefixes as $pfx) {
            $modTbl = SqlIdentifierValidator::assertIdentifier($pfx . 'core_module_records');
            $fldTbl = SqlIdentifierValidator::assertIdentifier($pfx . 'core_field_records');
            $modCols = SqlTableSchemaHelper::getTableColumns($pdo, $modTbl);
            $fldCols = SqlTableSchemaHelper::getTableColumns($pdo, $fldTbl);
            $hasCols = isset(
                $modCols['id'],
                $modCols['name'],
                $fldCols['module_id'],
                $fldCols['field_key'],
                $fldCols['picklist_id']
            );
            if (!$hasCols) {
                continue;
            }
            try {
                $stmt = $pdo->prepare(
                    "SELECT f.`picklist_id` FROM `{$fldTbl}` f "
                    . "INNER JOIN `{$modTbl}` m ON m.`id` = f.`module_id` "
                    . 'WHERE m.`name` = :mod AND f.`field_key` = :field AND f.`picklist_id` IS NOT NULL LIMIT 1'
                );
                $stmt->execute([':mod' => $mod, ':field' => $field]);
                $id = (int) $stmt->fetchColumn();
                if ($id > 0) {
                    return $id;
                }
            } catch (PDOException $e) {
                error_log('[SqlFieldPicklistNameResolver::queryFieldPicklistId] ' . $e->getMessage());
            }
        }

        return 0;
    }

    /**
     * @param list<string> $prefixes
     */
    private static function queryPicklistNameById(PDO $pdo, array $prefixes, int $picklistId): ?string
    {
        foreach ($prefixes as $pfx) {
            $pkTbl = SqlIdentifierValidator::assertIdentifier($pfx . 'core_picklist_records');
            $pkCols = SqlTableSchemaHelper::getTableColumns($pdo, $pkTbl);
            if (!isset($pkCols['id'], $pkCols['name'])) {
                continue;
            }
            try {
                $stmt = $pdo->prepare("SELECT `name` FROM `{$pkTbl}` WHERE `id` = :id LIMIT 1");
                $stmt->execute([':id' => $picklistId]);
                $name = trim((string) $stmt->fetchColumn());
                if ($name !== '') {
                    return $name;
                }
            } catch (PDOException $e) {
                error_log('[SqlFieldPicklistNameResolver::queryPicklistNameById] ' . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function buildPrefixOrder(?string $prefixOverride): array
    {
        $trimmed = trim((string) ($prefixOverride ?? ''));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : '';
        $initial = preg_match('/^[a-z]+_$/', $candidate) === 1 ? [$candidate] : [];
        $defaults = [
            AppTier::panel()->prefix(),
            AppTier::crm()->prefix(),
            AppTier::helpdesk()->prefix(),
            AppTier::shop()->prefix(),
            ...TierRegistry::prefixes(),
        ];

        return array_values(array_unique([...$initial, ...$defaults]));
    }
}
