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
        $coStructIn = $policy->enableCoOwners
            ? $this->bindStructurePlaceholders($context->actorStructureIds, $aliases->sidPrefix, $params)
            : null;
        $orClauses = $this->buildOwnershipVectorClauses(
            $module,
            $context,
            $policy,
            $aliases,
            $coStructIn,
            $params,
            $hasOwnerType
        );

        $paramPrefix = $aliases->paramPrefix;
        $accAlias = $aliases->accAlias;
        $accessCol = $aliases->accessCol;
        $userOwnersTable = $this->coOwnerBuilder->resolveUserOwnersTable($module);

        $params[":{$paramPrefix}_id3"] = $context->actorUserId;
        $params[":{$paramPrefix}_mod2"] = $module->name;
        $params[":{$paramPrefix}_id3_d"] = $context->actorUserId;
        $params[":{$paramPrefix}_mod2_d"] = $module->name;

        $directStructIn = ($policy->enableOwner && $hasOwnerType)
            ? $this->bindStructurePlaceholders($context->actorStructureIds, $aliases->sidPrefix . '_dir', $params)
            : null;
        $directStructClause = $directStructIn !== null
            ? sprintf(
                "(`%s`.`owner_type` = 'structure' AND `%s`.`owner` IN (%s)) OR ",
                $alias,
                $alias,
                $directStructIn
            )
            : '';
        $accAllowOwnerMatch = $this->buildAccessOwnerMatch($accAlias, $alias, $hasOwnerType);
        $accDenyOwnerMatch = $this->buildAccessOwnerMatch("{$accAlias}_d", $alias, $hasOwnerType);

        $orClauses[] = sprintf(
            "(`%s`.`%s` = 1 AND (%s"
            . "EXISTS (SELECT 1 FROM `{$userOwnersTable}` AS `{$accAlias}` "
            . "WHERE `{$accAlias}`.`user_id` = :{$paramPrefix}_id3 "
            . "AND `{$accAlias}`.`module_name` = :{$paramPrefix}_mod2 "
            . "AND ({$accAllowOwnerMatch}) "
            . "AND `{$accAlias}`.`can_read` = 1 AND `{$accAlias}`.`is_deny` = 0)))",
            $alias,
            $accessCol,
            $directStructClause
        );

        return sprintf(
            '((`%s`.`%s` >= 1 AND `%s`.`%s` <= 3) AND (%s)) '
            . "AND NOT EXISTS (SELECT 1 FROM `{$userOwnersTable}` AS `{$accAlias}_d` "
            . "WHERE `{$accAlias}_d`.`user_id` = :{$paramPrefix}_id3_d "
            . "AND `{$accAlias}_d`.`module_name` = :{$paramPrefix}_mod2_d "
            . "AND `{$accAlias}_d`.`is_deny` = 1 "
            . "AND ({$accDenyOwnerMatch}))",
            $alias,
            $accessCol,
            $alias,
            $accessCol,
            implode(' OR ', $orClauses)
        );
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
        ?string $structIn,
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
            $coTable = $this->coOwnerBuilder->resolveTable($module);
            $params[":{$paramPrefix}_id2"] = $context->actorUserId;
            $params[":{$paramPrefix}_json"] = (string) json_encode($context->actorUserId);
            $modParam1 = str_ends_with($coTable, 'core_record_co_owners') ? ":{$paramPrefix}_mod1" : null;
            if ($modParam1 !== null) {
                $params[$modParam1] = $module->name;
            }
            $clauses[] = $this->coOwnerBuilder->buildSubquery(
                $coTable,
                $alias,
                $subAlias,
                ":{$paramPrefix}_id2",
                $modParam1,
                $structIn
            );
            $clauses[] = sprintf(
                '(`%s`.`co_owners` IS NOT NULL AND JSON_CONTAINS(`%s`.`co_owners`, :%s_json))',
                $alias,
                $alias,
                $paramPrefix
            );
        }

        if ($policy->enableSharedWith && $context->actorEmail !== null && trim($context->actorEmail) !== '') {
            $sharedTable = $this->coOwnerBuilder->resolveSharedEmailsTable($module);
            if ($sharedTable !== '') {
                $params[":{$paramPrefix}_semail"] = strtolower(trim($context->actorEmail));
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
