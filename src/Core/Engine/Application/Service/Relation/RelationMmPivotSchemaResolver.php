<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Domain\Repository\EngineRelationQueryRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRelationQueryRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Inspects physical columns of M:M intermediate tables to support standard FK pairs,
 * underscore-normalized FKs, shared item pivots, entity-typed link tables, and polymorphic pivots.
 *
 * @phpstan-type PivotSpec array{
 *     mode: string, table: string, source_col: string, target_col: string,
 *     source_module: string, target_module: string, fixed_mod_col: string|null, fixed_mod_val: string|null
 * }
 */
final readonly class RelationMmPivotSchemaResolver
{
    public const string MODE_STANDARD = 'standard';
    public const string MODE_ENTITY_LINK = 'entity_link';
    public const string MODE_POLYMORPHIC = 'polymorphic';
    public const string MODE_MISSING = 'missing';

    private const array SYSTEM_ID_EXCLUSIONS = ['id', 'created_by', 'updated_by', 'owner', 'company_id', 'tenant_id'];

    public function __construct(
        private RelationMmFieldResolver $fieldResolver = new RelationMmFieldResolver(),
        private ?EngineRelationQueryRepositoryInterface $repository = null,
    ) {
    }

    /** @return PivotSpec */
    public function resolve(
        ?PDO $pdo, ModuleMetadata $sourceModule, ModuleMetadata $targetModule, RelationMmMetadata $relation
    ): array {
        $defaultSrc = SqlIdentifierValidator::assertIdentifier(
            $this->fieldResolver->resolveForeignKeyColumn($sourceModule->name)
        );
        $defaultTgt = SqlIdentifierValidator::assertIdentifier(
            $this->fieldResolver->resolveForeignKeyColumn($targetModule->name)
        );
        if ($relation->intermediateTable === '') {
            return $this->makeSpec(self::MODE_MISSING, '', $defaultSrc, $defaultTgt, $sourceModule, $targetModule);
        }
        $srcPrefix = TierRegistry::extractTablePrefix($sourceModule->tableName);
        $rawTable = $srcPrefix !== null
            ? TierRegistry::replaceTablePrefix($relation->intermediateTable, $srcPrefix) : $relation->intermediateTable;
        $table = SqlIdentifierValidator::assertIdentifier($rawTable);
        $cols = $pdo !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table)) : [];
        $driver = $pdo !== null ? strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) : '';
        if ($cols === []) {
            $mode = in_array($driver, ['mysql', 'sqlite'], true) ? self::MODE_MISSING : self::MODE_STANDARD;
            return $this->makeSpec($mode, $table, $defaultSrc, $defaultTgt, $sourceModule, $targetModule);
        }

        return (in_array($defaultSrc, $cols, true) && in_array($defaultTgt, $cols, true))
            ? $this->makeSpec(self::MODE_STANDARD, $table, $defaultSrc, $defaultTgt, $sourceModule, $targetModule)
            : $this->resolveNonStandardPivot($cols, $table, $defaultSrc, $defaultTgt, $sourceModule, $targetModule);
    }

    /** @param list<string> $cols @return PivotSpec */
    private function resolveNonStandardPivot(
        array $cols, string $table, string $defaultSrc, string $defaultTgt,
        ModuleMetadata $srcMod, ModuleMetadata $tgtMod
    ): array {
        if (count(array_intersect(['source_module', 'source_id', 'target_module', 'target_id'], $cols)) === 4) {
            return $this->makeSpec(self::MODE_POLYMORPHIC, $table, 'source_id', 'target_id', $srcMod, $tgtMod);
        }
        $entitySpec = $this->tryResolveEntityOrItemPivot($cols, $table, $defaultSrc, $defaultTgt, $srcMod, $tgtMod);
        if ($entitySpec !== null) {
            return $entitySpec;
        }
        [$srcCol, $tgtCol] = $this->resolveNormalizedOrTwoFkPair(
            $cols, $defaultSrc, $defaultTgt, $srcMod->name, $tgtMod->name
        );

        return ($srcCol !== null && $tgtCol !== null && $srcCol !== $tgtCol)
            ? $this->makeSpec(self::MODE_STANDARD, $table, $srcCol, $tgtCol, $srcMod, $tgtMod)
            : $this->makeSpec(self::MODE_MISSING, $table, $defaultSrc, $defaultTgt, $srcMod, $tgtMod);
    }

    /** @param list<string> $cols @return PivotSpec|null */
    private function tryResolveEntityOrItemPivot(
        array $cols, string $table, string $defaultSrc, string $defaultTgt,
        ModuleMetadata $srcMod, ModuleMetadata $tgtMod
    ): ?array {
        [$idCol, $modCol] = $this->detectTypedDiscriminatorCols($cols);
        $fkCol = $idCol !== null
            ? $this->findDedicatedEntityFkColumn($cols, $defaultSrc, $defaultTgt, [$idCol]) : null;
        if ($fkCol === null || $idCol === null || $modCol === null) {
            return null;
        }
        $srcOwnsFk = $this->doesModuleOwnFk($fkCol, $defaultSrc, $defaultTgt, $srcMod->name);
        $discMod = $srcOwnsFk ? $tgtMod->name : $srcMod->name;
        $discVal = $modCol === 'item_type' ? self::singularizeItemType($discMod) : $discMod;

        return $this->makeSpec(
            self::MODE_ENTITY_LINK, $table,
            $srcOwnsFk ? $fkCol : $idCol, $srcOwnsFk ? $idCol : $fkCol,
            $srcMod, $tgtMod, [$modCol, $discVal]
        );
    }

    /** @param list<string> $cols @return array{0: string|null, 1: string|null} */
    private function detectTypedDiscriminatorCols(array $cols): array
    {
        foreach ([['entity_id', 'entity_module'], ['item_id', 'item_type'], ['item_id', 'module_name']] as $pair) {
            if (in_array($pair[0], $cols, true) && in_array($pair[1], $cols, true)) {
                return $pair;
            }
        }
        return [null, null];
    }

    /** @param list<string> $cols @return array{0: string|null, 1: string|null} */
    private function resolveNormalizedOrTwoFkPair(
        array $cols, string $defaultSrc, string $defaultTgt, string $srcName, string $tgtName
    ): array {
        $srcMatch = $this->findNormalizedFkMatch($cols, $defaultSrc, $srcName, []);
        $tgtMatch = $this->findNormalizedFkMatch($cols, $defaultTgt, $tgtName, $srcMatch !== null ? [$srcMatch] : []);
        if ($srcMatch !== null && $tgtMatch !== null) {
            return [$srcMatch, $tgtMatch];
        }
        if (in_array('source_id', $cols, true) && in_array('target_id', $cols, true)) {
            return ['source_id', 'target_id'];
        }
        $fkCols = array_values(array_filter(
            $cols,
            static fn(string $c): bool => str_ends_with($c, '_id')
                && !in_array($c, self::SYSTEM_ID_EXCLUSIONS, true) && SqlIdentifierValidator::isValid($c)
        ));

        $orderedPair = $this->doesModuleOwnFk($fkCols[0] ?? '', $defaultSrc, $defaultTgt, $srcName)
            ? [$fkCols[0] ?? null, $fkCols[1] ?? null]
            : [$fkCols[1] ?? null, $fkCols[0] ?? null];

        return count($fkCols) === 2 ? $orderedPair : [null, null];
    }

    private function doesModuleOwnFk(string $fkCol, string $defaultSrc, string $defaultTgt, string $srcName): bool
    {
        if (self::normKey($fkCol) === self::normKey($defaultSrc)) {
            return true;
        }
        if (self::normKey($fkCol) === self::normKey($defaultTgt)) {
            return false;
        }
        $fkStem = self::normKey((string) preg_replace('/_id$/', '', $fkCol));
        return $fkStem !== '' && str_starts_with(self::normKey($srcName), $fkStem);
    }

    /** @param list<string> $cols @param list<string> $exclude */
    private function findNormalizedFkMatch(array $cols, string $defaultFk, string $modName, array $exclude): ?string
    {
        $targets = [
            self::normKey($defaultFk),
            self::normKey($modName . '_id'),
            self::normKey(self::singularizeItemType($modName) . '_id'),
        ];
        foreach ($cols as $col) {
            if (!in_array($col, $exclude, true) && SqlIdentifierValidator::isValid($col)
                && in_array(self::normKey($col), $targets, true)
            ) {
                return $col;
            }
        }
        return null;
    }

    /** @param list<string> $cols @param list<string> $exclude */
    private function findDedicatedEntityFkColumn(
        array $cols, string $defaultSrc, string $defaultTgt, array $exclude
    ): ?string {
        foreach ([$defaultSrc, $defaultTgt] as $pref) {
            $m = $this->findNormalizedFkMatch($cols, $pref, (string) preg_replace('/_id$/', '', $pref), $exclude);
            if ($m !== null) {
                return $m;
            }
        }
        foreach ($cols as $col) {
            if (!in_array($col, $exclude, true) && !in_array($col, self::SYSTEM_ID_EXCLUSIONS, true)
                && str_ends_with($col, '_id') && SqlIdentifierValidator::isValid($col)
            ) {
                return $col;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $info */
    public function buildRelatedFromAndJoinSql(array $info, string $targetTableName): string
    {
        $target = SqlIdentifierValidator::quote($targetTableName);
        $pivot = SqlIdentifierValidator::quote((string) $info['table']);
        if (($info['mode'] ?? self::MODE_STANDARD) !== self::MODE_POLYMORPHIC) {
            return sprintf('%s AS rel JOIN %s AS t ON %s', $pivot, $target, $this->buildRelatedJoinCondition($info));
        }
        return "{$target} AS t JOIN (SELECT `target_id` AS `related_id` FROM {$pivot} "
            . 'WHERE `source_module` = :_mm_smod1 AND `source_id` = :source_id AND `target_module` = :_mm_tmod1 '
            . "UNION SELECT `source_id` AS `related_id` FROM {$pivot} "
            . 'WHERE `target_module` = :_mm_smod2 AND `target_id` = :_mm_sid2 AND `source_module` = :_mm_tmod2'
            . ') AS rel ON t.`id` = rel.`related_id`';
    }

    /** @param array<string, mixed> $info */
    public function buildRelatedJoinCondition(array $info): string
    {
        return (($info['mode'] ?? self::MODE_STANDARD) === self::MODE_POLYMORPHIC)
            ? 't.`id` = rel.`related_id`'
            : 't.`id` = rel.' . SqlIdentifierValidator::quote((string) $info['target_col']);
    }

    /** @param array<string, mixed> $relationInfo @param array<string, mixed> &$params @return list<string> */
    public static function buildRelatedPivotConditions(
        string $sourceCol, int $sourceRecordId, string $targetModuleName, array $relationInfo, array &$params
    ): array {
        $mode = (string) ($relationInfo['mode'] ?? self::MODE_STANDARD);
        if ($mode === self::MODE_POLYMORPHIC) {
            self::bindPolymorphicParams($relationInfo, $sourceRecordId, $targetModuleName, ':_mm_', $params);
            return [];
        }
        $conds = ['rel.' . SqlIdentifierValidator::quote($sourceCol) . ' = :source_id'];
        $modSql = self::buildEntityModPredicate($relationInfo, $targetModuleName, ':_mm_ent_mod', $params);
        if ($modSql !== '') {
            $conds[] = $modSql;
        }

        return $conds;
    }

    /** @param array<string, mixed> $relationInfo @param array<string, mixed> &$params */
    public static function buildAvailableNotInSubquery(
        array $relationInfo, int $sourceId, string $targetModuleName, array &$params
    ): string {
        $mode = (string) ($relationInfo['mode'] ?? self::MODE_STANDARD);
        if ($mode === self::MODE_MISSING || (string) ($relationInfo['table'] ?? '') === '') {
            unset($params[':source_id']);
            return '1 = 1';
        }
        $quotedTable = SqlIdentifierValidator::quote((string) $relationInfo['table']);
        if ($mode === self::MODE_POLYMORPHIC) {
            self::bindPolymorphicParams($relationInfo, $sourceId, $targetModuleName, ':_mm_av_', $params);
            return "t.`id` NOT IN (SELECT rel.`target_id` FROM {$quotedTable} AS rel "
                . 'WHERE rel.`source_module` = :_mm_av_smod1 AND rel.`source_id` = :source_id '
                . 'AND rel.`target_module` = :_mm_av_tmod1 '
                . "UNION SELECT rel2.`source_id` FROM {$quotedTable} AS rel2 "
                . 'WHERE rel2.`target_module` = :_mm_av_smod2 AND rel2.`target_id` = :_mm_av_sid2 '
                . 'AND rel2.`source_module` = :_mm_av_tmod2)';
        }
        $modPred = self::buildEntityModPredicate($relationInfo, $targetModuleName, ':_mm_av_emod', $params);

        return sprintf(
            't.`id` NOT IN (SELECT rel.%s FROM %s AS rel WHERE rel.%s = :source_id%s)',
            SqlIdentifierValidator::quote((string) $relationInfo['target_col']), $quotedTable,
            SqlIdentifierValidator::quote((string) $relationInfo['source_col']),
            $modPred !== '' ? " AND {$modPred}" : ''
        );
    }

    /** @param array<string, mixed> $info @param array<string, mixed> &$params */
    private static function bindPolymorphicParams(
        array $info, int $sourceId, string $targetModuleName, string $prefix, array &$params
    ): void {
        $smod = (string) ($info['source_module'] ?? '');
        $tmod = (string) ($info['target_module'] ?? $targetModuleName);
        $params[$prefix . 'smod1'] = $smod;
        $params[$prefix . 'tmod1'] = $tmod;
        $params[$prefix . 'smod2'] = $smod;
        $params[$prefix . 'sid2'] = $sourceId;
        $params[$prefix . 'tmod2'] = $tmod;
    }

    /** @param array<string, mixed> $info @param array<string, mixed> &$params */
    private static function buildEntityModPredicate(
        array $info, string $targetModuleName, string $paramBase, array &$params
    ): string {
        $fixedCol = $info['fixed_mod_col'] ?? null;
        if (($info['mode'] ?? '') !== self::MODE_ENTITY_LINK || !is_string($fixedCol) || $fixedCol === '') {
            return '';
        }
        $fixedVal = (string) ($info['fixed_mod_val'] ?? '');
        $qFixed = SqlIdentifierValidator::quote($fixedCol);
        $params[$paramBase] = $fixedCol === 'item_type' ? self::singularizeItemType($fixedVal) : $fixedVal;
        if ($fixedCol !== 'item_type') {
            return "rel.{$qFixed} = {$paramBase}";
        }
        $params[$paramBase . '_pl'] = $targetModuleName;

        return "rel.{$qFixed} IN ({$paramBase}, {$paramBase}_pl)";
    }

    /** @param array<string, mixed> $info */
    public function executeLink(PDO $pdo, array $info, int $sourceRecordId, int $targetRecordId): bool
    {
        return ($this->repository ?? new SqlEngineRelationQueryRepository($pdo))
            ->executeMmPivotLink($info, $sourceRecordId, $targetRecordId);
    }

    /** @param array<string, mixed> $info */
    public function executeUnlink(PDO $pdo, array $info, int $sourceRecordId, int $targetRecordId): bool
    {
        return ($this->repository ?? new SqlEngineRelationQueryRepository($pdo))
            ->executeMmPivotUnlink($info, $sourceRecordId, $targetRecordId);
    }

    /** @param array{0: string|null, 1: string|null} $fixedFilter @return PivotSpec */
    private function makeSpec(
        string $mode, string $table, string $srcCol, string $tgtCol,
        ModuleMetadata $srcMod, ModuleMetadata $tgtMod, array $fixedFilter = [null, null]
    ): array {
        return [
            'mode' => $mode, 'table' => $table, 'source_col' => $srcCol, 'target_col' => $tgtCol,
            'source_module' => $srcMod->name, 'target_module' => $tgtMod->name,
            'fixed_mod_col' => $fixedFilter[0], 'fixed_mod_val' => $fixedFilter[1],
        ];
    }

    private static function normKey(string $key): string { return str_replace('_', '', strtolower(trim($key))); }

    private static function singularizeItemType(string $name): string
    {
        if (str_ends_with($name, 'ies')) {
            return substr($name, 0, -3) . 'y';
        }
        return str_ends_with($name, 's') ? substr($name, 0, -1) : $name;
    }
}
