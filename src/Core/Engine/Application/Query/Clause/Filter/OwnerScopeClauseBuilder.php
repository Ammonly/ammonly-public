<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;

/**
 * Dedicated builder for SQL owner scope filter clauses.
 *
 * Honors per-tier, per-module `SharingFieldPolicy` (`owner`, `co_owners`, `shared_with`),
 * organizational structure units, and explicit `core_access_user_owners` sharing/deny rules.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class OwnerScopeClauseBuilder
{
    public function __construct(private CoOwnerClauseBuilder $coOwnerBuilder)
    {
    }

    /**
     * Builds SQL owner scope condition.
     *
     * @param ModuleMetadata       $module  Module metadata.
     * @param PermissionContext    $context Security context.
     * @param array<string, mixed> $params  Accumulated parameters.
     * @param-out array<string, mixed> $params
     * @param OwnerScopeAliases    $aliases Aliases configuration.
     * @return string
     */
    public function buildCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        OwnerScopeAliases $aliases = new OwnerScopeAliases(),
    ): string {
        $alias = $module->tableAlias;
        $policy = $this->coOwnerBuilder->resolveSharingPolicy($module, $context->actorTierId);
        $hasOwnerType = $this->coOwnerBuilder->hasOwnerTypeColumn($module);
        $orClauses = $this->buildOwnershipVectorClauses(
            $module,
            $context,
            $policy,
            $aliases,
            $params,
            $hasOwnerType
        );

        $paramPrefix = $aliases->paramPrefix;
        $accAlias = $aliases->accAlias;
        $accessCol = $aliases->accessCol;
        $userOwnersTable = $this->coOwnerBuilder->resolveUserOwnersTable($module);

        $hasAllowRules = $this->coOwnerBuilder->hasMatchingRowsOnMysql(
            $userOwnersTable,
            '`user_id` = ? AND `module_name` = ? AND `can_read` = 1 AND `is_deny` = 0',
            [$context->actorUserId, $module->name]
        );
        $hasDenyRules = $this->coOwnerBuilder->hasMatchingRowsOnMysql(
            $userOwnersTable,
            '`user_id` = ? AND `module_name` = ? AND `is_deny` = 1',
            [$context->actorUserId, $module->name]
        );

        $directStructIn = ($policy->enableOwner && $hasOwnerType)
            ? $this->bindStructurePlaceholders($context->actorStructureIds, $aliases->sidPrefix . '_dir', $params)
            : null;
        if ($hasAllowRules) {
            $params[":{$paramPrefix}_id3"] = $context->actorUserId;
            $params[":{$paramPrefix}_mod2"] = $module->name;
            $directStructClause = $directStructIn !== null
                ? sprintf(
                    "(`%s`.`owner_type` = 'structure' AND `%s`.`owner` IN (%s)) OR ",
                    $alias,
                    $alias,
                    $directStructIn
                )
                : '';
            $accAllowOwnerMatch = $this->buildAccessOwnerMatch($accAlias, $alias, $hasOwnerType);
            $orClauses[] = sprintf(
                "(`%s`.`%s` = 1 AND (%sEXISTS (SELECT 1 FROM `{$userOwnersTable}` AS `{$accAlias}` "
                . "WHERE `{$accAlias}`.`user_id` = :{$paramPrefix}_id3 "
                . "AND `{$accAlias}`.`module_name` = :{$paramPrefix}_mod2 "
                . "AND ({$accAllowOwnerMatch}) AND `{$accAlias}`.`can_read` = 1 AND `{$accAlias}`.`is_deny` = 0)))",
                $alias,
                $accessCol,
                $directStructClause
            );
        } elseif ($directStructIn !== null) {
            $orClauses[] = sprintf(
                "(`%s`.`%s` = 1 AND `%s`.`owner_type` = 'structure' AND `%s`.`owner` IN (%s))",
                $alias,
                $accessCol,
                $alias,
                $alias,
                $directStructIn
            );
        }

        $orSql = $orClauses !== [] ? implode(' OR ', $orClauses) : '1 = 0';
        $baseScope = sprintf(
            '((`%s`.`%s` >= 1 AND `%s`.`%s` <= 3) AND (%s))',
            $alias,
            $accessCol,
            $alias,
            $accessCol,
            $orSql
        );
        if (!$hasDenyRules) {
            return $baseScope;
        }

        $params[":{$paramPrefix}_id3_d"] = $context->actorUserId;
        $params[":{$paramPrefix}_mod2_d"] = $module->name;
        $accDenyOwnerMatch = $this->buildAccessOwnerMatch("{$accAlias}_d", $alias, $hasOwnerType);

        return $baseScope
            . " AND NOT EXISTS (SELECT 1 FROM `{$userOwnersTable}` AS `{$accAlias}_d` "
            . "WHERE `{$accAlias}_d`.`user_id` = :{$paramPrefix}_id3_d "
            . "AND `{$accAlias}_d`.`module_name` = :{$paramPrefix}_mod2_d "
            . "AND `{$accAlias}_d`.`is_deny` = 1 AND ({$accDenyOwnerMatch}))";
    }

    /**
     * @param array<int, int>      $structIds
     * @param array<string, mixed> $params
     * @param-out array<string, mixed> $params
     */
    private function bindStructurePlaceholders(array $structIds, string $sidPrefix, array &$params): ?string
    {
        if ($structIds === []) {
            return null;
        }
        $placeholders = [];
        foreach ($structIds as $sIdx => $sId) {
            $pName = ":{$sidPrefix}_sid_{$sIdx}";
            $placeholders[] = $pName;
            $params[$pName] = $sId;
        }

        return implode(', ', $placeholders);
    }

    /**
     * @param array<string, mixed> $params
     * @param-out array<string, mixed> $params
     * @return list<string>
     */
    private function buildOwnershipVectorClauses(
        ModuleMetadata $module,
        PermissionContext $context,
        SharingFieldPolicy $policy,
        OwnerScopeAliases $aliases,
        array &$params,
        bool $hasOwnerType = false,
    ): array {
        $alias = $module->tableAlias;
        $paramPrefix = $aliases->paramPrefix;
        $subAlias = $aliases->subAlias;
        $clauses = [];

        if ($policy->enableOwner) {
            $params[":{$paramPrefix}_id1"] = $context->actorUserId;
            $clauses[] = $hasOwnerType
                ? sprintf(
                    "((`%s`.`owner_type` = 'user' OR `%s`.`owner_type` IS NULL) AND `%s`.`owner` = :%s_id1)",
                    $alias,
                    $alias,
                    $alias,
                    $paramPrefix
                )
                : sprintf('`%s`.`owner` = :%s_id1', $alias, $paramPrefix);
        }

        if ($policy->enableCoOwners) {
            $this->appendCoOwnerVectorClauses($module, $context, $aliases, $clauses, $params);
        }

        if ($policy->enableSharedWith && $context->actorEmail !== null && trim($context->actorEmail) !== '') {
            $sharedTable = $this->coOwnerBuilder->resolveSharedEmailsTable($module);
            $normEmail = strtolower(trim($context->actorEmail));
            if (
                $sharedTable !== ''
                && $this->coOwnerBuilder->hasMatchingRowsOnMysql(
                    $sharedTable,
                    '`email` = ? AND `module_name` = ?',
                    [$normEmail, $module->name]
                )
            ) {
                $params[":{$paramPrefix}_semail"] = $normEmail;
                $params[":{$paramPrefix}_smod"] = $module->name;
                $clauses[] = $this->coOwnerBuilder->buildSharedEmailsSubquery(
                    $sharedTable,
                    $alias,
                    "{$subAlias}_se",
                    ":{$paramPrefix}_semail",
                    ":{$paramPrefix}_smod"
                );
            }
        }

        return $clauses;
    }

    /**
     * @param list<string>         &$clauses
     * @param array<string, mixed> &$params
     */
    private function appendCoOwnerVectorClauses(
        ModuleMetadata $module,
        PermissionContext $context,
        OwnerScopeAliases $aliases,
        array &$clauses,
        array &$params,
    ): void {
        $alias = $module->tableAlias;
        $paramPrefix = $aliases->paramPrefix;
        $coTable = $this->coOwnerBuilder->resolveTable($module);
        if ($this->hasActorCoOwnerRows($coTable, $module->name, $context)) {
            $structIn = $this->bindStructurePlaceholders($context->actorStructureIds, $aliases->sidPrefix, $params);
            $params[":{$paramPrefix}_id2"] = $context->actorUserId;
            $modParam1 = str_ends_with($coTable, 'core_record_co_owners') ? ":{$paramPrefix}_mod1" : null;
            if ($modParam1 !== null) {
                $params[$modParam1] = $module->name;
            }
            $clauses[] = $this->coOwnerBuilder->buildSubquery(
                $coTable,
                $alias,
                $aliases->subAlias,
                ":{$paramPrefix}_id2",
                $modParam1,
                $structIn
            );
        }
        if ($this->coOwnerBuilder->getPdo() === null) {
            $params[":{$paramPrefix}_json"] = (string) json_encode($context->actorUserId);
            $clauses[] = sprintf(
                '(`%s`.`co_owners` IS NOT NULL AND JSON_CONTAINS(`%s`.`co_owners`, :%s_json))',
                $alias,
                $alias,
                $paramPrefix
            );
        } elseif ($this->coOwnerBuilder->hasModuleColumn($module, 'co_owners')) {
            $hasSharedCol = $this->coOwnerBuilder->hasModuleColumn($module, 'is_shared');
            $hasAnySharedRow = !$hasSharedCol || $this->coOwnerBuilder->hasMatchingRowsOnMysql(
                $module->tableName,
                '`is_shared` = 1'
            );
            if ($hasAnySharedRow) {
                $params[":{$paramPrefix}_json"] = (string) json_encode($context->actorUserId);
                $sharedGuard = $hasSharedCol ? sprintf('`%s`.`is_shared` = 1 AND ', $alias) : '';
                $clauses[] = sprintf(
                    '(%s`%s`.`co_owners` IS NOT NULL AND JSON_CONTAINS(`%s`.`co_owners`, :%s_json))',
                    $sharedGuard,
                    $alias,
                    $alias,
                    $paramPrefix
                );
            }
        }
    }

    private function hasActorCoOwnerRows(string $coTable, string $moduleName, PermissionContext $context): bool
    {
        $isCentral = str_ends_with($coTable, 'core_record_co_owners');
        $userWhere = $isCentral ? '`module_name` = ? AND `user_id` = ?' : '`user_id` = ?';
        $userBinds = $isCentral ? [$moduleName, $context->actorUserId] : [$context->actorUserId];
        if ($this->coOwnerBuilder->hasMatchingRowsOnMysql($coTable, $userWhere, $userBinds)) {
            return true;
        }
        if ($context->actorStructureIds === []) {
            return false;
        }
        $sids = array_values($context->actorStructureIds);
        $ph = implode(', ', array_fill(0, count($sids), '?'));
        $structWhere = ($isCentral ? '`module_name` = ? AND ' : '')
            . "`owner_type` = 'structure' AND `structure_id` IN ({$ph})";
        $structBinds = $isCentral ? array_merge([$moduleName], $sids) : $sids;

        return $this->coOwnerBuilder->hasMatchingRowsOnMysql($coTable, $structWhere, $structBinds);
    }

    private function buildAccessOwnerMatch(string $accTableAlias, string $recordAlias, bool $hasOwnerType): string
    {
        if ($hasOwnerType) {
            return "`{$accTableAlias}`.`owner_type` = 'all' "
                . "OR (`{$accTableAlias}`.`owner_type` = 'user' "
                . "AND (`{$recordAlias}`.`owner_type` = 'user' OR `{$recordAlias}`.`owner_type` IS NULL) "
                . "AND `{$accTableAlias}`.`owner_id` = `{$recordAlias}`.`owner`) "
                . "OR (`{$accTableAlias}`.`owner_type` = 'structure' "
                . "AND `{$recordAlias}`.`owner_type` = 'structure' "
                . "AND `{$accTableAlias}`.`owner_id` = `{$recordAlias}`.`owner`)";
        }

        return "`{$accTableAlias}`.`owner_type` = 'all' "
            . "OR (`{$accTableAlias}`.`owner_type` = 'user' "
            . "AND `{$accTableAlias}`.`owner_id` = `{$recordAlias}`.`owner`)";
    }
}
