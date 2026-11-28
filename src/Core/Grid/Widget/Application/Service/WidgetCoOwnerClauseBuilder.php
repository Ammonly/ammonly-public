<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Builds validated SQL owner/co-owner WHERE conditions and resolves co-owner tables for widget aggregations.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final class WidgetCoOwnerClauseBuilder
{
    private const string TABLE_CENTRAL_CO_OWNERS = 'core_record_co_owners';

    /** @var array<string, bool> */
    private static array $tableExistsCache = [];

    private readonly ?string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix !== null
            ? SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix')
            : null;
    }

    /** Clears table existence cache (useful for testing). */
    public static function clearTableCache(): void
    {
        self::$tableExistsCache = [];
    }

    /**
     * Appends SQL condition matching primary owner or assigned co-owners and structure.
     *
     * @param array<int, FieldMetadata> $fields
     * @param list<string>              &$extraWhere
     * @param array<string, mixed>      &$queryParams
     */
    public function appendCoOwnerCondition(
        ModuleMetadata $module,
        array $fields,
        PermissionContext $context,
        array &$extraWhere,
        array &$queryParams
    ): void {
        $alias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $structIds = $context->actorStructureIds;
        $target = $this->resolveCoOwnersTarget($module);

        $queryParams[':curr_actor_uid1'] = $context->actorUserId;
        $queryParams[':curr_actor_uid2'] = $context->actorUserId;
        if (!$target['isDedicated']) {
            $queryParams[':curr_actor_mod'] = $module->name;
        }

        $jsonClause = $this->buildJsonCoOwnerClause($alias, $fields, $context, $queryParams);
        $subAlias = '_co_wid';
        $modCond = $target['isDedicated'] ? '' : "`{$subAlias}`.`module_name` = :curr_actor_mod AND ";
        $coTable = SqlIdentifierValidator::assertIdentifier($target['table'], 'co_owners_table');

        if (!empty($structIds)) {
            $structPlaceholders = [];
            foreach ($structIds as $sIdx => $sId) {
                $pName = ':curr_act_sid_' . $sIdx;
                $structPlaceholders[] = $pName;
                $queryParams[$pName] = $sId;
            }
            $structIn = implode(', ', $structPlaceholders);

            $extraWhere[] = sprintf(
                '((`%s`.`owner` = :curr_actor_uid1) '
                . 'OR EXISTS (SELECT 1 FROM `%s` AS `%s` '
                . 'WHERE %s`%s`.`record_id` = `%s`.`id` '
                . 'AND (`%s`.`user_id` = :curr_actor_uid2 OR `%s`.`structure_id` IN (%s)))%s)',
                $alias,
                $coTable,
                $subAlias,
                $modCond,
                $subAlias,
                $alias,
                $subAlias,
                $subAlias,
                $structIn,
                $jsonClause
            );

            return;
        }

        $extraWhere[] = sprintf(
            '((`%s`.`owner` = :curr_actor_uid1) '
            . 'OR EXISTS (SELECT 1 FROM `%s` AS `%s` '
            . 'WHERE %s`%s`.`record_id` = `%s`.`id` '
            . 'AND `%s`.`user_id` = :curr_actor_uid2)%s)',
            $alias,
            $coTable,
            $subAlias,
            $modCond,
            $subAlias,
            $alias,
            $subAlias,
            $jsonClause
        );
    }

    /**
     * Resolves dedicated co-owners table or falls back to active tier central table.
     *
     * @return array{table: string, isDedicated: bool}
     */
    public function resolveCoOwnersTarget(ModuleMetadata $module): array
    {
        $rawPrefix = preg_match('/^([phcsa])_/', $module->tableName, $m) === 1
            ? $m[1] . '_'
            : ($this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix());
        $prefix = SqlIdentifierValidator::assertIdentifier($rawPrefix, 'table_prefix');

        $candidates = array_values(array_unique([
            $module->tableName . '_co_owners',
            $prefix . 'mod_' . $module->name . '_records_co_owners',
            $prefix . self::TABLE_CENTRAL_CO_OWNERS,
        ]));

        foreach ($candidates as $candidate) {
            if ($this->isTablePresent($candidate)) {
                return [
                    'table'       => SqlIdentifierValidator::assertIdentifier($candidate, 'co_owners_table'),
                    'isDedicated' => !str_contains($candidate, self::TABLE_CENTRAL_CO_OWNERS),
                ];
            }
        }

        return [
            'table'       => SqlIdentifierValidator::assertIdentifier($prefix . self::TABLE_CENTRAL_CO_OWNERS),
            'isDedicated' => false,
        ];
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      &$queryParams
     */
    private function buildJsonCoOwnerClause(
        string $alias,
        array $fields,
        PermissionContext $context,
        array &$queryParams
    ): string {
        $hasCoOwners = array_any(
            $fields,
            static fn(FieldMetadata $f): bool => $f->fieldKey === 'co_owners' || $f->columnExpression === 'co_owners'
        );
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (!$hasCoOwners || $driver === 'sqlite') {
            return '';
        }

        $queryParams[':curr_actor_json'] = (string) json_encode($context->actorUserId);

        return sprintf(
            ' OR (`%s`.`co_owners` IS NOT NULL AND JSON_CONTAINS(`%s`.`co_owners`, :curr_actor_json))',
            $alias,
            $alias
        );
    }

    /** Verifies physical existence of a table. */
    private function isTablePresent(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }
        if (isset(self::$tableExistsCache[$tableName])) {
            return self::$tableExistsCache[$tableName];
        }

        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $exists = $this->pdo->query("SELECT 1 FROM {$quoted} LIMIT 0") !== false;
        } catch (PDOException) {
            $exists = false;
        }

        return self::$tableExistsCache[$tableName] = $exists;
    }
}
