<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Generates LEFT JOIN SQL fragments and additional SELECT expressions for relational UiTypes.
 */
final class RelationResolver implements ResettableCacheInterface
{
    /** @var array<string, bool> Bounded PDO-scoped cache of existing table names. */
    private static array $existingTablesCache = [];
    private readonly string $tablePrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function clearCache(): void
    {
        self::$existingTablesCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * Generates LEFT JOIN SQL clauses for all relational fields.
     *
     * For each field with a relation_table defined, produces a JOIN:
     * LEFT JOIN `{relation_table}` `rel_{field_key}`
     *     ON `rel_{field_key}`.`{relation_key}` = `{table_alias}`.`{field_key}`
     *
     * @param array<int, FieldMetadata> $fields     All field definitions for the module.
     * @param string                    $tableAlias The main table alias (e.g., 'c').
     * @return string SQL LEFT JOIN fragment (may be empty string if no relations).
     */
    public function buildJoins(array $fields, string $tableAlias): string
    {
        $joins = [];

        foreach ($fields as $field) {
            if (!$field->hasRelation() || !$this->isRelationTableAccessible($field->relationTable)) {
                continue;
            }

            $safeRelTable = SqlIdentifierValidator::assertIdentifier($field->relationTable);
            $safeRelKey = SqlIdentifierValidator::assertIdentifier($field->relationKey);
            $safeFieldKey = SqlIdentifierValidator::assertIdentifier($field->fieldKey);
            $safeAlias = SqlIdentifierValidator::assertIdentifier($tableAlias);
            $joinAlias = 'rel_' . $safeFieldKey;

            $joins[] = sprintf(
                'LEFT JOIN `%s` `%s` ON `%s`.`%s` = `%s`.`%s`',
                $safeRelTable,
                $joinAlias,
                $joinAlias,
                $safeRelKey,
                $safeAlias,
                $safeFieldKey
            );

            if ($this->shouldJoinSyncActors($field, $safeRelTable)) {
                [$actorTier, $actorEntityType] = $this->resolveSyncActorScope();
                $joins[] = sprintf(
                    "LEFT JOIN `p_core_sync_actors` `sync_act_%s` ON `sync_act_%s`.`entity_id` = `%s`.`%s` "
                    . "AND `sync_act_%s`.`tier` = '%s' AND `sync_act_%s`.`entity_type` = '%s'",
                    $safeFieldKey,
                    $safeFieldKey,
                    $safeAlias,
                    $safeFieldKey,
                    $safeFieldKey,
                    $actorTier,
                    $safeFieldKey,
                    $actorEntityType
                );
            }
        }

        return implode(' ', $joins);
    }

    /**
     * Generates additional SELECT expressions for relation label columns.
     *
     * For each relational field, adds a SELECT expression:
     * `rel_{field_key}`.`{relation_label}` AS `{field_key}_label`
     *
     * This allows the query result to carry both the FK id and the resolved label.
     *
     * @param array<int, FieldMetadata> $fields  All field definitions for the module.
     * @return array<int, string> List of additional SELECT expressions.
     */
    public function buildSelectExpressions(array $fields): array
    {
        $expressions = [];

        foreach ($fields as $field) {
            if (!$field->hasRelation() || $field->relationLabel === null) {
                continue;
            }

            if (!$this->isRelationTableAccessible($field->relationTable)) {
                $safeFieldKey = SqlIdentifierValidator::assertIdentifier($field->fieldKey);
                $expressions[] = sprintf('NULL AS `%s`', $safeFieldKey . '_label');
                continue;
            }

            foreach ($this->buildRelationalExpressions($field) as $expr) {
                $expressions[] = $expr;
            }
        }

        return $expressions;
    }

    /**
     * @return array<int, string>
     */
    private function buildRelationalExpressions(FieldMetadata $field): array
    {
        $safeFieldKey = SqlIdentifierValidator::assertIdentifier($field->fieldKey);
        $joinAlias = 'rel_' . $safeFieldKey;
        $safeRelTable = SqlIdentifierValidator::assertIdentifier($field->relationTable);
        $isUserField = AppTier::isUsersTable($safeRelTable) || $field->uitypeName === 'user_reference';
        $hasSyncActors = $this->shouldJoinSyncActors($field, $safeRelTable);

        if ($hasSyncActors) {
            return $this->buildSyncActorExpressions($field, $joinAlias);
        }

        $cols = array_values(array_filter(array_map('trim', explode(',', (string) $field->relationLabel))));
        $safeCols = array_map(
            static fn(string $col): string => SqlIdentifierValidator::assertIdentifier($col),
            $cols
        );
        $exprs = count($safeCols) > 1
            ? [$this->buildMultiColConcatExpression($joinAlias, $safeCols, $safeFieldKey)]
            : [sprintf(
                '`%s`.`%s` AS `%s`',
                $joinAlias,
                $safeCols[0] ?? SqlIdentifierValidator::assertIdentifier((string) $field->relationLabel),
                $safeFieldKey . '_label'
            )];

        if ($isUserField) {
            $exprs[] = sprintf('`%s`.`avatar_url` AS `%s`', $joinAlias, $safeFieldKey . '_avatar');
        }

        return $exprs;
    }

    /**
     * @return array<int, string>
     */
    private function buildSyncActorExpressions(FieldMetadata $field, string $joinAlias): array
    {
        $safeFieldKey = SqlIdentifierValidator::assertIdentifier($field->fieldKey);
        $rawLabel = (string) $field->relationLabel;
        $cols = array_values(array_filter(array_map('trim', explode(',', $rawLabel))));
        $safeCols = $cols !== []
            ? array_map(static fn(string $col): string => SqlIdentifierValidator::assertIdentifier($col), $cols)
            : [SqlIdentifierValidator::assertIdentifier($rawLabel)];

        $syncAlias = 'sync_act_' . $safeFieldKey;
        if (count($safeCols) > 1) {
            $concatParts = array_map(
                static fn(string $col): string => sprintf("COALESCE(`%s`.`%s`, '')", $joinAlias, $col),
                $safeCols
            );
            $primaryExpr = sprintf("TRIM(CONCAT_WS(' ', %s))", implode(', ', $concatParts));
        } else {
            $primaryExpr = sprintf('TRIM(`%s`.`%s`)', $joinAlias, $safeCols[0]);
        }

        return [
            sprintf(
                "COALESCE(NULLIF(%s, ''), `%s`.`full_name`) AS `%s`",
                $primaryExpr,
                $syncAlias,
                $safeFieldKey . '_label'
            ),
            sprintf(
                'COALESCE(`%s`.`avatar_url`, `%s`.`avatar_url`) AS `%s`',
                $joinAlias,
                $syncAlias,
                $safeFieldKey . '_avatar'
            ),
        ];
    }

    /**
     * @param array<int, string> $cols
     */
    private function buildMultiColConcatExpression(string $joinAlias, array $cols, string $fieldKey): string
    {
        $concatParts = array_map(
            static fn(string $col): string => sprintf("COALESCE(`%s`.`%s`, '')", $joinAlias, $col),
            $cols
        );
        return sprintf("TRIM(CONCAT_WS(' ', %s)) AS `%s`", implode(', ', $concatParts), $fieldKey . '_label');
    }

    private function shouldJoinSyncActors(FieldMetadata $field, string $safeRelTable): bool
    {
        return str_starts_with($safeRelTable, 'p_')
            && ($field->uitypeName === 'user_reference' || AppTier::isUsersTable($safeRelTable))
            && $this->isRelationTableAccessible('p_core_sync_actors');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveSyncActorScope(): array
    {
        if (str_starts_with($this->tablePrefix, 'h_')) {
            return ['helpdesk', 'helpdesk_user'];
        }
        if (str_starts_with($this->tablePrefix, 's_')) {
            return ['shop', 'customer'];
        }

        return ['crm', 'user'];
    }

    private function isRelationTableAccessible(?string $tableName): bool
    {
        if ($tableName === null || $tableName === '') {
            return false;
        }

        if ($this->pdo === null) {
            return true;
        }

        $cacheKey = spl_object_id($this->pdo) . ':' . $tableName;
        if (!BoundedLruMap::has(self::$existingTablesCache, $cacheKey)) {
            try {
                $driver = (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
                $stmt = $driver === 'sqlite'
                    ? $this->pdo->prepare(
                        "SELECT 1 FROM sqlite_master WHERE type IN ('table', 'view') AND name = :table_name LIMIT 1"
                    )
                    : $this->pdo->prepare(
                        'SELECT 1 FROM information_schema.TABLES '
                        . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name LIMIT 1'
                    );
                $stmt->execute([':table_name' => $tableName]);
                $exists = $stmt->fetchColumn() !== false;
                $stmt->closeCursor();
                BoundedLruMap::put(self::$existingTablesCache, $cacheKey, $exists, 256, self::class);
            } catch (\Exception) {
                BoundedLruMap::put(self::$existingTablesCache, $cacheKey, false, 256, self::class);
            }
        }

        return (bool) BoundedLruMap::get(self::$existingTablesCache, $cacheKey);
    }
}

