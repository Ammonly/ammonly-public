<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Essential Projection Resolver.
 *
 * Resolves essential select projections (ID, special access/status, favorite, pin) and detects module features.
 *
 * @package App\Core\Engine\Application\Query
 */
final readonly class EssentialProjectionResolver
{
    private const string FORMAT_COL_AS = '`%s`.`%s` AS `%s`';

    private string $tablePrefix;

    /**
     * EssentialProjectionResolver constructor.
     *
     * @param PDO         $pdo         Database connection for escaping literals.
     * @param string|null $tablePrefix Optional database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Ensures essential system fields (id, status, favorite, pin) are included in SELECT projection.
     *
     * @param array<int, string>        $selectExprs   Base select column expressions.
     * @param ModuleMetadata            $module        Target module metadata.
     * @param array<int, FieldMetadata> $fields        All module fields.
     * @param array<int, FieldMetadata> $visibleFields Fields currently visible.
     * @param PermissionContext         $context       Security context.
     * @return array<int, string> Augmented select expressions.
     */
    public function ensureEssentialSelects(
        array             $selectExprs,
        ModuleMetadata    $module,
        array             $fields,
        array             $visibleFields,
        PermissionContext $context,
    ): array {
        $pkCol = $module->primaryKey !== '' ? $module->primaryKey : 'id';
        $features = $this->detectModuleFeatures($fields);

        $hasId = false;
        $hasAccessCol = false;
        $visibleKeys = [];
        $accessCol = $features['accessCol'];

        foreach ($visibleFields as $f) {
            $visibleKeys[] = $f->fieldKey;
            if ($f->fieldKey === 'id' || $f->fieldKey === $pkCol) {
                $hasId = true;
            }
            if ($accessCol !== null && $f->fieldKey === $accessCol) {
                $hasAccessCol = true;
            }
        }

        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safePk = SqlIdentifierValidator::assertIdentifier($pkCol);

        if (!$hasId) {
            $selectExprs[] = sprintf(self::FORMAT_COL_AS, $safeAlias, $safePk, 'id');
        }
        if (!$hasAccessCol && $accessCol !== null) {
            $safeAccess = SqlIdentifierValidator::assertIdentifier($accessCol);
            $selectExprs[] = sprintf(self::FORMAT_COL_AS, $safeAlias, $safeAccess, $safeAccess);
        }
        if ($features['hasFavorite']) {
            $selectExprs[] = $this->buildFavoriteSelectExpr($module, $safePk, $context->actorUserId);
        }
        if (in_array(CoOwnerSnapshotColumn::COLUMN, $visibleKeys, true)) {
            $coExpr = (new CoOwnerSnapshotColumn())->expression($this->pdo, $module, sprintf('`%s`', $safeAlias));
            $selectExprs[] = $coExpr ?? 'NULL AS `co_owners`';
        }
        if ($features['hasPinned'] && !in_array('is_pinned', $visibleKeys, true)) {
            $selectExprs[] = sprintf(self::FORMAT_COL_AS, $safeAlias, 'is_pinned', 'is_pinned');
        }
        $selectExprs = $this->appendExclusiveDefaultSelects($selectExprs, $module, $safeAlias, $fields, $visibleKeys);

        return $this->appendCompositeSubfieldSelects($selectExprs, $safeAlias, $fields, $visibleFields, $visibleKeys);
    }

    /**
     * Ensures `is_default` (and `view_type` + `code` for typed template modules) are always projected
     * so DataGrid row actions (`Set as default`, `Preview storefront`) work regardless of filter columns.
     *
     * @param array<int, string>        $selectExprs
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $visibleKeys
     * @return array<int, string>
     */
    private function appendExclusiveDefaultSelects(
        array $selectExprs,
        ModuleMetadata $module,
        string $safeAlias,
        array $fields,
        array &$visibleKeys,
    ): array {
        $byType = $module->hasModuleCapability('exclusive_default_by_type');
        $global = $module->hasModuleCapability('exclusive_default_global');
        $storefront = $module->hasModuleCapability('exclusive_storefront_default');
        if (!$byType && !$global && !$storefront) {
            return $selectExprs;
        }

        $required = [];
        if ($byType) {
            $required = ['is_default', 'view_type', 'code'];
        } elseif ($global) {
            $required = ['is_default'];
        }
        if ($storefront) {
            $required[] = 'is_storefront_default';
        }
        $physical = [];
        foreach ($fields as $f) {
            if (!$f->isVirtual()) {
                $physical[$f->fieldKey] = true;
            }
        }
        foreach ($required as $col) {
            if (isset($physical[$col]) && !in_array($col, $visibleKeys, true)) {
                $safeCol = SqlIdentifierValidator::assertIdentifier($col);
                $selectExprs[] = sprintf(self::FORMAT_COL_AS, $safeAlias, $safeCol, $safeCol);
                $visibleKeys[] = $col;
            }
        }

        return $selectExprs;
    }

    /**
     * Appends underlying physical columns for any visible virtual composite field.
     *
     * @param array<int, string>        $selectExprs
     * @param array<int, FieldMetadata> $fields
     * @param array<int, FieldMetadata> $visibleFields
     * @param array<int, string>        $visibleKeys
     * @return array<int, string>
     */
    private function appendCompositeSubfieldSelects(
        array $selectExprs,
        string $safeAlias,
        array $fields,
        array $visibleFields,
        array $visibleKeys,
    ): array {
        $physicalFieldMap = [];
        foreach ($fields as $f) {
            if (!$f->isVirtual()) {
                $physicalFieldMap[$f->fieldKey] = $f;
            }
        }

        $addedKeys = $visibleKeys;
        foreach ($visibleFields as $vf) {
            if (!$vf->isVirtual()) {
                continue;
            }
            foreach ($vf->getCompositeFields() as $subKey) {
                if (in_array($subKey, $addedKeys, true) || !isset($physicalFieldMap[$subKey])) {
                    continue;
                }
                $safeSub = SqlIdentifierValidator::assertIdentifier($subKey);
                $selectExprs[] = sprintf(self::FORMAT_COL_AS, $safeAlias, $safeSub, $safeSub);
                $addedKeys[] = $subKey;
            }
        }

        return $selectExprs;
    }

    /**
     * Detects special system capabilities supported by the module fields.
     *
     * @param array<int, FieldMetadata> $fields Module fields list.
     * @return array{hasRecordStatus: bool, accessCol: string|null, hasFavorite: bool, hasPinned: bool} Feature flags.
     */
    public function detectModuleFeatures(array $fields): array
    {
        $features = [
            'hasRecordStatus' => false,
            'accessCol'       => null,
            'hasFavorite'     => false,
            'hasPinned'       => false,
        ];
        foreach ($fields as $f) {
            if ($f->fieldKey === 'special_access' || $f->uitypeName === 'special_access') {
                $features['hasRecordStatus'] = true;
                $features['accessCol']       = 'special_access';
            } elseif ($f->fieldKey === 'record_status' && $features['accessCol'] === null) {
                $features['hasRecordStatus'] = true;
                $features['accessCol']       = 'record_status';
            }
            if ($f->fieldKey === 'is_favorite' || $f->uitypeName === 'favorite') {
                $features['hasFavorite'] = true;
            }
            if ($f->fieldKey === 'is_pinned' || $f->uitypeName === 'pin') {
                $features['hasPinned'] = true;
            }
        }

        return $features;
    }

    /**
     * Builds SQL expression for resolving favorite status for current user.
     *
     * @param ModuleMetadata $module Module metadata.
     * @param string         $pkCol  Primary key column name.
     * @param int            $userId Current authenticated user ID.
     * @return string Subquery expression.
     */
    public function buildFavoriteSelectExpr(ModuleMetadata $module, string $pkCol, int $userId): string
    {
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safePk = SqlIdentifierValidator::assertIdentifier($pkCol);
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($module->tableName))) ?? $this->tablePrefix;
        $target = RecordCompanionTableResolver::resolveFavoritesTarget(
            $this->pdo,
            $prefix,
            $module->name,
            $module->tableName,
            false
        );
        if ($target['table'] !== null && $target['isDedicated']) {
            return sprintf(
                '(SELECT COUNT(1) > 0 FROM %s AS `_fav` '
                . 'WHERE `_fav`.`record_id` = `%s`.`%s` AND `_fav`.`user_id` = %d) AS `is_favorite`',
                SqlIdentifierValidator::quote($target['table']),
                $safeAlias,
                $safePk,
                $userId
            );
        }

        $favTable = SqlIdentifierValidator::quote($prefix . 'core_record_favorites');

        return sprintf(
            '(SELECT COUNT(1) > 0 FROM %s AS `_fav` '
            . 'WHERE `_fav`.`module_name` = %s AND `_fav`.`record_id` = `%s`.`%s` '
            . 'AND `_fav`.`user_id` = %d) AS `is_favorite`',
            $favTable,
            $this->pdo->quote($module->name),
            $safeAlias,
            $safePk,
            $userId
        );
    }
}
