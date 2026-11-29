<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Inspects physical columns of M:M intermediate tables to support standard FK pairs,
 * entity-typed link tables (`<fk>_id`, `entity_module`, `entity_id`), and generic
 * polymorphic link tables (`source_module`, `source_id`, `target_module`, `target_id`).
 *
 * @package App\Core\Engine\Application\Service\Relation
 */
final readonly class RelationMmPivotSchemaResolver
{
    public const string MODE_STANDARD = 'standard';
    public const string MODE_ENTITY_LINK = 'entity_link';
    public const string MODE_POLYMORPHIC = 'polymorphic';

    public function __construct(
        private RelationMmFieldResolver $fieldResolver = new RelationMmFieldResolver(),
    ) {
    }

    /**
     * @return array{
     *     mode: string,
     *     table: string,
     *     source_col: string,
     *     target_col: string,
     *     source_module: string,
     *     target_module: string,
     *     fixed_mod_col: string|null,
     *     fixed_mod_val: string|null
     * }
     */
    public function resolve(
        ?PDO $pdo,
        ModuleMetadata $sourceModule,
        ModuleMetadata $targetModule,
        RelationMmMetadata $relation,
    ): array {
        $srcPrefix = TierRegistry::extractTablePrefix($sourceModule->tableName);
        $rawTable = $srcPrefix !== null
            ? TierRegistry::replaceTablePrefix($relation->intermediateTable, $srcPrefix)
            : $relation->intermediateTable;
        $table = SqlIdentifierValidator::assertIdentifier($rawTable);
        $defaultSrc = SqlIdentifierValidator::assertIdentifier(
            $this->fieldResolver->resolveForeignKeyColumn($sourceModule->name)
        );
        $defaultTgt = SqlIdentifierValidator::assertIdentifier(
            $this->fieldResolver->resolveForeignKeyColumn($targetModule->name)
        );

        $cols = $pdo !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table)) : [];
        $hasDefaultPair = $cols === [] || (in_array($defaultSrc, $cols, true) && in_array($defaultTgt, $cols, true));
        if ($hasDefaultPair) {
            return $this->makeSpec(self::MODE_STANDARD, $table, $defaultSrc, $defaultTgt, $sourceModule, $targetModule);
        }

        return $this->resolveNonStandardPivot($cols, $table, $defaultSrc, $defaultTgt, $sourceModule, $targetModule);
    }

    /**
     * @param list<string> $cols
     * @return array{
     *     mode: string,
     *     table: string,
     *     source_col: string,
     *     target_col: string,
     *     source_module: string,
     *     target_module: string,
     *     fixed_mod_col: string|null,
     *     fixed_mod_val: string|null
     * }
     */
    private function resolveNonStandardPivot(
        array $cols,
        string $table,
        string $defaultSrc,
        string $defaultTgt,
        ModuleMetadata $srcMod,
        ModuleMetadata $tgtMod,
    ): array {
        $isPoly = count(array_intersect(['source_module', 'source_id', 'target_module', 'target_id'], $cols)) === 4;
        if ($isPoly) {
            return $this->makeSpec(self::MODE_POLYMORPHIC, $table, 'source_id', 'target_id', $srcMod, $tgtMod);
        }

        $fkCol = (in_array('entity_module', $cols, true) && in_array('entity_id', $cols, true))
            ? $this->findDedicatedEntityFkColumn($cols, $defaultSrc, $defaultTgt)
            : null;
        if ($fkCol !== null) {
            $srcOwnsFk = $fkCol === $defaultSrc
                || ($fkCol !== $defaultTgt && str_starts_with($srcMod->name, rtrim($fkCol, '_id')));
            return $this->makeSpec(
                self::MODE_ENTITY_LINK,
                $table,
                $srcOwnsFk ? $fkCol : 'entity_id',
                $srcOwnsFk ? 'entity_id' : $fkCol,
                $srcMod,
                $tgtMod,
                ['entity_module', $srcOwnsFk ? $tgtMod->name : $srcMod->name],
            );
        }

        $useGenericIds = in_array('source_id', $cols, true) && in_array('target_id', $cols, true);
        $srcCol = $useGenericIds ? 'source_id' : $defaultSrc;
        $tgtCol = $useGenericIds ? 'target_id' : $defaultTgt;

        return $this->makeSpec(self::MODE_STANDARD, $table, $srcCol, $tgtCol, $srcMod, $tgtMod);
    }

    /**
     * @param array{0: string|null, 1: string|null} $fixedFilter
     * @return array{
     *     mode: string,
     *     table: string,
     *     source_col: string,
     *     target_col: string,
     *     source_module: string,
     *     target_module: string,
     *     fixed_mod_col: string|null,
     *     fixed_mod_val: string|null
     * }
     */
    private function makeSpec(
        string $mode,
        string $table,
        string $srcCol,
        string $tgtCol,
        ModuleMetadata $srcMod,
        ModuleMetadata $tgtMod,
        array $fixedFilter = [null, null],
    ): array {
        return [
            'mode'          => $mode,
            'table'         => $table,
            'source_col'    => $srcCol,
            'target_col'    => $tgtCol,
            'source_module' => $srcMod->name,
            'target_module' => $tgtMod->name,
            'fixed_mod_col' => $fixedFilter[0],
            'fixed_mod_val' => $fixedFilter[1],
        ];
    }

    /**
     * @param list<string> $cols
     */
    private function findDedicatedEntityFkColumn(array $cols, string $defaultSrc, string $defaultTgt): ?string
    {
        foreach ([$defaultSrc, $defaultTgt] as $preferred) {
            if (in_array($preferred, $cols, true)) {
                return $preferred;
            }
        }
        foreach ($cols as $col) {
            if ($col !== 'entity_id' && str_ends_with($col, '_id') && SqlIdentifierValidator::isValid($col)) {
                return $col;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $info
     */
    public function buildRelatedJoinCondition(array $info): string
    {
        if (($info['mode'] ?? self::MODE_STANDARD) === self::MODE_POLYMORPHIC) {
            return '((rel.`source_module` = :_mm_smod1 AND rel.`source_id` = :source_id '
                . 'AND rel.`target_module` = :_mm_tmod1 AND t.`id` = rel.`target_id`) '
                . 'OR (rel.`target_module` = :_mm_smod2 AND rel.`target_id` = :_mm_sid2 '
                . 'AND rel.`source_module` = :_mm_tmod2 AND t.`id` = rel.`source_id`))';
        }

        return 't.`id` = rel.' . SqlIdentifierValidator::quote((string) $info['target_col']);
    }

    /**
     * @param array<string, mixed> $relationInfo
     * @param array<string, mixed> &$params
     * @return list<string>
     */
    public static function buildRelatedPivotConditions(
        string $sourceCol,
        int $sourceRecordId,
        string $targetModuleName,
        array $relationInfo,
        array &$params,
    ): array {
        $mode = (string) ($relationInfo['mode'] ?? self::MODE_STANDARD);
        if ($mode === self::MODE_POLYMORPHIC) {
            $params[':_mm_smod1'] = (string) ($relationInfo['source_module'] ?? '');
            $params[':_mm_tmod1'] = (string) ($relationInfo['target_module'] ?? $targetModuleName);
            $params[':_mm_smod2'] = (string) ($relationInfo['source_module'] ?? '');
            $params[':_mm_sid2'] = $sourceRecordId;
            $params[':_mm_tmod2'] = (string) ($relationInfo['target_module'] ?? $targetModuleName);

            return [];
        }

        $conds = ['rel.' . SqlIdentifierValidator::quote($sourceCol) . ' = :source_id'];
        if (
            $mode === self::MODE_ENTITY_LINK
            && !empty($relationInfo['fixed_mod_col'])
            && is_string($relationInfo['fixed_mod_col'])
        ) {
            $conds[] = 'rel.' . SqlIdentifierValidator::quote($relationInfo['fixed_mod_col']) . ' = :_mm_ent_mod';
            $params[':_mm_ent_mod'] = (string) ($relationInfo['fixed_mod_val'] ?? '');
        }

        return $conds;
    }

    /**
     * @param array<string, mixed> $relationInfo
     * @param array<string, mixed> &$params
     */
    public static function buildAvailableNotInSubquery(
        array $relationInfo,
        int $sourceId,
        string $targetModuleName,
        array &$params,
    ): string {
        $mode = (string) ($relationInfo['mode'] ?? self::MODE_STANDARD);
        $quotedTable = SqlIdentifierValidator::quote((string) $relationInfo['table']);
        if ($mode === self::MODE_POLYMORPHIC) {
            $params[':_mm_av_smod1'] = (string) ($relationInfo['source_module'] ?? '');
            $params[':_mm_av_tmod1'] = (string) ($relationInfo['target_module'] ?? $targetModuleName);
            $params[':_mm_av_smod2'] = (string) ($relationInfo['source_module'] ?? '');
            $params[':_mm_av_sid2'] = $sourceId;
            $params[':_mm_av_tmod2'] = (string) ($relationInfo['target_module'] ?? $targetModuleName);

            return "t.`id` NOT IN (SELECT rel.`target_id` FROM {$quotedTable} AS rel "
                . 'WHERE rel.`source_module` = :_mm_av_smod1 AND rel.`source_id` = :source_id '
                . 'AND rel.`target_module` = :_mm_av_tmod1 '
                . "UNION SELECT rel2.`source_id` FROM {$quotedTable} AS rel2 "
                . 'WHERE rel2.`target_module` = :_mm_av_smod2 AND rel2.`target_id` = :_mm_av_sid2 '
                . 'AND rel2.`source_module` = :_mm_av_tmod2)';
        }
        if (
            $mode === self::MODE_ENTITY_LINK
            && !empty($relationInfo['fixed_mod_col'])
            && is_string($relationInfo['fixed_mod_col'])
        ) {
            $params[':_mm_av_emod'] = (string) ($relationInfo['fixed_mod_val'] ?? '');

            return sprintf(
                't.`id` NOT IN (SELECT rel.%s FROM %s AS rel WHERE rel.%s = :source_id AND rel.%s = :_mm_av_emod)',
                SqlIdentifierValidator::quote((string) $relationInfo['target_col']),
                $quotedTable,
                SqlIdentifierValidator::quote((string) $relationInfo['source_col']),
                SqlIdentifierValidator::quote($relationInfo['fixed_mod_col']),
            );
        }

        return sprintf(
            't.`id` NOT IN (SELECT rel.%s FROM %s AS rel WHERE rel.%s = :source_id)',
            SqlIdentifierValidator::quote((string) $relationInfo['target_col']),
            $quotedTable,
            SqlIdentifierValidator::quote((string) $relationInfo['source_col']),
        );
    }

    /**
     * @param array<string, mixed> $info
     */
    public function executeLink(PDO $pdo, array $info, int $sourceRecordId, int $targetRecordId): bool
    {
        $kw = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $tbl = SqlIdentifierValidator::quote((string) $info['table']);
        if (($info['mode'] ?? '') === self::MODE_POLYMORPHIC) {
            $sql = "{$kw} INTO {$tbl} (`source_module`, `source_id`, `target_module`, `target_id`) "
                . 'VALUES (:smod, :source_id, :tmod, :target_id)';

            return $pdo->prepare($sql)->execute([
                ':smod' => (string) $info['source_module'], ':source_id' => $sourceRecordId,
                ':tmod' => (string) $info['target_module'], ':target_id' => $targetRecordId,
            ]);
        }
        if (($info['mode'] ?? '') === self::MODE_ENTITY_LINK && !empty($info['fixed_mod_col'])) {
            $sql = sprintf(
                '%s INTO %s (%s, %s, %s) VALUES (:source_id, :target_id, :entity_mod)',
                $kw,
                $tbl,
                SqlIdentifierValidator::quote((string) $info['source_col']),
                SqlIdentifierValidator::quote((string) $info['target_col']),
                SqlIdentifierValidator::quote((string) $info['fixed_mod_col']),
            );

            return $pdo->prepare($sql)->execute([
                ':source_id' => $sourceRecordId,
                ':target_id' => $targetRecordId,
                ':entity_mod' => (string) ($info['fixed_mod_val'] ?? ''),
            ]);
        }
        $sql = sprintf(
            '%s INTO %s (%s, %s) VALUES (:source_id, :target_id)',
            $kw,
            $tbl,
            SqlIdentifierValidator::quote((string) $info['source_col']),
            SqlIdentifierValidator::quote((string) $info['target_col']),
        );

        return $pdo->prepare($sql)->execute([':source_id' => $sourceRecordId, ':target_id' => $targetRecordId]);
    }

    /**
     * @param array<string, mixed> $info
     */
    public function executeUnlink(PDO $pdo, array $info, int $sourceRecordId, int $targetRecordId): bool
    {
        $tbl = SqlIdentifierValidator::quote((string) $info['table']);
        if (($info['mode'] ?? '') === self::MODE_POLYMORPHIC) {
            $sql = "DELETE FROM {$tbl} WHERE "
                . '(`source_module` = :smod1 AND `source_id` = :sid1 '
                . 'AND `target_module` = :tmod1 AND `target_id` = :tid1) '
                . 'OR (`target_module` = :smod2 AND `target_id` = :sid2 '
                . 'AND `source_module` = :tmod2 AND `source_id` = :tid2)';

            return $pdo->prepare($sql)->execute([
                ':smod1' => (string) $info['source_module'], ':sid1' => $sourceRecordId,
                ':tmod1' => (string) $info['target_module'], ':tid1' => $targetRecordId,
                ':smod2' => (string) $info['source_module'], ':sid2' => $sourceRecordId,
                ':tmod2' => (string) $info['target_module'], ':tid2' => $targetRecordId,
            ]);
        }
        if (($info['mode'] ?? '') === self::MODE_ENTITY_LINK && !empty($info['fixed_mod_col'])) {
            $sql = sprintf(
                'DELETE FROM %s WHERE %s = :source_id AND %s = :target_id AND %s = :entity_mod',
                $tbl,
                SqlIdentifierValidator::quote((string) $info['source_col']),
                SqlIdentifierValidator::quote((string) $info['target_col']),
                SqlIdentifierValidator::quote((string) $info['fixed_mod_col']),
            );

            return $pdo->prepare($sql)->execute([
                ':source_id' => $sourceRecordId,
                ':target_id' => $targetRecordId,
                ':entity_mod' => (string) ($info['fixed_mod_val'] ?? ''),
            ]);
        }
        $sql = sprintf(
            'DELETE FROM %s WHERE %s = :source_id AND %s = :target_id',
            $tbl,
            SqlIdentifierValidator::quote((string) $info['source_col']),
            SqlIdentifierValidator::quote((string) $info['target_col']),
        );

        return $pdo->prepare($sql)->execute([':source_id' => $sourceRecordId, ':target_id' => $targetRecordId]);
    }
}
