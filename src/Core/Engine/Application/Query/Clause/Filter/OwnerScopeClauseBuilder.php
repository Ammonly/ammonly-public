<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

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
    private SparseOwnerScopeResolver $sparseResolver;

    public function __construct(
        private CoOwnerClauseBuilder $coOwnerBuilder,
        ?SparseOwnerScopeResolver $sparseResolver = null,
    ) {
        $this->sparseResolver = $sparseResolver ?? new SparseOwnerScopeResolver($this->coOwnerBuilder);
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
        $policy = $this->coOwnerBuilder->resolveSharingPolicy($module, $context->actorTierId);
        $hasOwnerType = $this->coOwnerBuilder->hasOwnerTypeColumn($module);
        $coTable = $policy->enableCoOwners ? $this->coOwnerBuilder->resolveTable($module) : '';
        $hasCoOwners = $policy->enableCoOwners && $this->hasActorCoOwnerRows($coTable, $module->name, $context);
        $sharedTable = ($policy->enableSharedWith && $context->actorEmail !== null && trim($context->actorEmail) !== '')
            ? $this->coOwnerBuilder->resolveSharedEmailsTable($module)
            : '';
        $normEmail = $sharedTable !== '' ? strtolower(trim((string) $context->actorEmail)) : '';
        $isDedicatedShared = $sharedTable !== '' && str_ends_with($sharedTable, '_shared');
        $hasSharedEmails = $sharedTable !== ''
            && $this->coOwnerBuilder->hasMatchingRowsOnMysql(
                $sharedTable,
                $isDedicatedShared ? '`email` = ?' : '`email` = ? AND `module_name` = ?',
                $isDedicatedShared ? [$normEmail] : [$normEmail, $module->name]
            );

        $userOwnersTable = $this->coOwnerBuilder->resolveUserOwnersTable($module);
        $tierId = $this->resolveAccessTableTierId($module, $userOwnersTable);
        $hasAllowRules = $this->probeUserOwnersRule(
            $userOwnersTable, $tierId, $context->actorUserId, $module->name, false
        );
        $hasDenyRules = $this->probeUserOwnersRule(
            $userOwnersTable, $tierId, $context->actorUserId, $module->name, true
        );

        $baseScope = $this->sparseResolver->tryResolveCondition($module, $context, $aliases, [
            'policy'          => $policy,
            'hasOwnerType'    => $hasOwnerType,
            'hasCoOwners'     => $hasCoOwners,
            'hasSharedEmails' => $hasSharedEmails,
            'hasAllowRules'   => $hasAllowRules,
            'tierId'          => $tierId,
        ], $params);

        if ($baseScope === null) {
            $baseScope = $this->buildDisjunctiveBaseScope($module, $context, $aliases, [
                'policy'          => $policy,
                'hasOwnerType'    => $hasOwnerType,
                'coTable'         => $coTable,
                'hasCoOwners'     => $hasCoOwners,
                'sharedTable'     => $sharedTable,
                'normEmail'       => $normEmail,
                'hasSharedEmails' => $hasSharedEmails,
                'userOwnersTable' => $userOwnersTable,
                'tierId'          => $tierId,
                'hasAllowRules'   => $hasAllowRules,
            ], $params);
        }

        if (!$hasDenyRules || $baseScope === '1 = 0') {
            return $baseScope;
        }

        return $this->appendDenyRuleGuard(
            $baseScope,
            $module,
            $context,
            $aliases,
            ['table' => $userOwnersTable, 'tierId' => $tierId, 'hasOwnerType' => $hasOwnerType],
            $params
        );
    }

    private function resolveAccessTableTierId(ModuleMetadata $module, string $userOwnersTable): ?int
    {
        $prefix = TierRegistry::extractTablePrefix($module->tableName)
            ?? TierRegistry::extractTablePrefix($userOwnersTable);
        $tierId = $prefix !== null ? AppTier::tryFromPrefix($prefix)?->tierId() : null;
        $pdo = $this->coOwnerBuilder->getPdo();
        if (
            $tierId === null
            || ($pdo !== null && !SqlTableSchemaHelper::hasColumn($pdo, $userOwnersTable, 'tier_id'))
        ) {
            return null;
        }

        return $tierId;
    }

    private function probeUserOwnersRule(
        string $userOwnersTable,
        ?int $tierId,
        int $actorUserId,
        string $moduleName,
        bool $isDeny,
    ): bool {
        $tierSql = $tierId !== null ? '`tier_id` = ? AND ' : '';
        $where = $isDeny
            ? "{$tierSql}`user_id` = ? AND `module_name` = ? AND `is_deny` = 1"
            : "{$tierSql}`user_id` = ? AND `module_name` = ? AND `can_read` = 1 AND `is_deny` = 0";
        $binds = $tierId !== null ? [$tierId, $actorUserId, $moduleName] : [$actorUserId, $moduleName];

        return $this->coOwnerBuilder->hasMatchingRowsOnMysql($userOwnersTable, $where, $binds);
    }

    /**
     * @param array{
     *     policy: SharingFieldPolicy, hasOwnerType: bool, coTable: string, hasCoOwners: bool,
     *     sharedTable: string, normEmail: string, hasSharedEmails: bool,
     *     userOwnersTable: string, tierId: int|null, hasAllowRules: bool
     * } $state
     * @param array<string, mixed>     $params
     * @param-out array<string, mixed> $params
     */
    private function buildDisjunctiveBaseScope(
        ModuleMetadata $module,
        PermissionContext $context,
        OwnerScopeAliases $aliases,
        array $state,
        array &$params,
    ): string {
        $alias = $module->tableAlias;
        $accessCol = $aliases->accessCol;
        $orClauses = $this->buildOwnershipVectorClauses($module, $context, $aliases, $state, $params);
        $directStructIn = ($state['policy']->enableOwner && $state['hasOwnerType'])
            ? $this->bindStructurePlaceholders($context->actorStructureIds, $aliases->sidPrefix . '_dir', $params)
            : null;

        if ($state['hasAllowRules']) {
            $orClauses[] = $this->buildAllowRulesClause(
                $module, $context, $aliases, $state, $directStructIn, $params
            );
        } elseif ($directStructIn !== null) {
            $orClauses[] = sprintf(
                "(`%s`.`%s` = 1 AND `%s`.`owner_type` = 'structure' AND `%s`.`owner` IN (%s))",
                $alias, $accessCol, $alias, $alias, $directStructIn
            );
        }

        $orSql = $orClauses !== [] ? implode(' OR ', $orClauses) : '1 = 0';

        return sprintf(
            '((`%s`.`%s` >= 1 AND `%s`.`%s` <= 3) AND (%s))',
            $alias, $accessCol, $alias, $accessCol, $orSql
        );
    }

    /**
     * @param array{userOwnersTable: string, tierId: int|null, hasOwnerType: bool, ...} $state
     * @param array<string, mixed>                                                      $params
     * @param-out array<string, mixed>                                                  $params
     */
    private function buildAllowRulesClause(
        ModuleMetadata $module,
        PermissionContext $context,
        OwnerScopeAliases $aliases,
        array $state,
        ?string $directStructIn,
        array &$params,
    ): string {
        $alias = $module->tableAlias;
        $paramPrefix = $aliases->paramPrefix;
        $accAlias = $aliases->accAlias;
        $userOwnersTable = $state['userOwnersTable'];
        $tierId = $state['tierId'];
        $tierSql = '';
        if ($tierId !== null) {
            $params[":{$paramPrefix}_acc_tier_id"] = $tierId;
            $tierSql = "`{$accAlias}`.`tier_id` = :{$paramPrefix}_acc_tier_id AND ";
        }
        $params[":{$paramPrefix}_id3"] = $context->actorUserId;
        $params[":{$paramPrefix}_mod2"] = $module->name;
        $directStructClause = $directStructIn !== null
            ? sprintf("(`%s`.`owner_type` = 'structure' AND `%s`.`owner` IN (%s)) OR ", $alias, $alias, $directStructIn)
            : '';
        $accAllowOwnerMatch = $this->buildAccessOwnerMatch($accAlias, $alias, $state['hasOwnerType']);

        return sprintf(
            "(`%s`.`%s` = 1 AND (%sEXISTS (SELECT 1 FROM `{$userOwnersTable}` AS `{$accAlias}` "
            . "WHERE {$tierSql}`{$accAlias}`.`user_id` = :{$paramPrefix}_id3 "
            . "AND `{$accAlias}`.`module_name` = :{$paramPrefix}_mod2 "
            . "AND ({$accAllowOwnerMatch}) AND `{$accAlias}`.`can_read` = 1 AND `{$accAlias}`.`is_deny` = 0)))",
            $alias,
            $aliases->accessCol,
            $directStructClause
        );
    }

    /**
     * @param array{table: string, tierId: int|null, hasOwnerType: bool} $denySpec
     * @param array<string, mixed>                                       $params
     * @param-out array<string, mixed>                                   $params
     */
    private function appendDenyRuleGuard(
        string $baseScope,
        ModuleMetadata $module,
        PermissionContext $context,
        OwnerScopeAliases $aliases,
        array $denySpec,
        array &$params,
    ): string {
        $paramPrefix = $aliases->paramPrefix;
        $denyAlias = "{$aliases->accAlias}_d";
        $tierId = $denySpec['tierId'];
        $tierSql = '';
        if ($tierId !== null) {
            $params[":{$paramPrefix}_acc_tier_id_d"] = $tierId;
            $tierSql = "`{$denyAlias}`.`tier_id` = :{$paramPrefix}_acc_tier_id_d AND ";
        }
        $params[":{$paramPrefix}_id3_d"] = $context->actorUserId;
        $params[":{$paramPrefix}_mod2_d"] = $module->name;
        $accDenyOwnerMatch = $this->buildAccessOwnerMatch($denyAlias, $module->tableAlias, $denySpec['hasOwnerType']);

        return $baseScope
            . " AND NOT EXISTS (SELECT 1 FROM `{$denySpec['table']}` AS `{$denyAlias}` "
            . "WHERE {$tierSql}`{$denyAlias}`.`user_id` = :{$paramPrefix}_id3_d "
            . "AND `{$denyAlias}`.`module_name` = :{$paramPrefix}_mod2_d "
            . "AND `{$denyAlias}`.`is_deny` = 1 AND ({$accDenyOwnerMatch}))";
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
     * @param array{
     *     policy: SharingFieldPolicy, hasOwnerType: bool, coTable: string, hasCoOwners: bool,
     *     sharedTable: string, normEmail: string, hasSharedEmails: bool
     * } $state
     * @param array<string, mixed>     $params
     * @param-out array<string, mixed> $params
     * @return list<string>
     */
    private function buildOwnershipVectorClauses(
        ModuleMetadata $module,
        PermissionContext $context,
        OwnerScopeAliases $aliases,
        array $state,
        array &$params,
    ): array {
        $alias = $module->tableAlias;
        $paramPrefix = $aliases->paramPrefix;
        $clauses = [];

        if ($state['policy']->enableOwner) {
            $params[":{$paramPrefix}_id1"] = $context->actorUserId;
            $clauses[] = $state['hasOwnerType']
                ? sprintf(
                    "((`%s`.`owner_type` = 'user' OR `%s`.`owner_type` IS NULL) AND `%s`.`owner` = :%s_id1)",
                    $alias, $alias, $alias, $paramPrefix
                )
                : sprintf('`%s`.`owner` = :%s_id1', $alias, $paramPrefix);
        }

        if ($state['hasCoOwners']) {
            $structIn = $this->bindStructurePlaceholders($context->actorStructureIds, $aliases->sidPrefix, $params);
            $params[":{$paramPrefix}_id2"] = $context->actorUserId;
            $modParam1 = str_ends_with($state['coTable'], 'core_record_co_owners') ? ":{$paramPrefix}_mod1" : null;
            if ($modParam1 !== null) {
                $params[$modParam1] = $module->name;
            }
            $clauses[] = $this->coOwnerBuilder->buildSubquery(
                $state['coTable'], $alias, $aliases->subAlias, ":{$paramPrefix}_id2", $modParam1, $structIn
            );
        }

        if ($state['hasSharedEmails']) {
            $params[":{$paramPrefix}_semail"] = $state['normEmail'];
            $smodParam = str_ends_with($state['sharedTable'], '_shared') ? null : ":{$paramPrefix}_smod";
            if ($smodParam !== null) {
                $params[$smodParam] = $module->name;
            }
            $clauses[] = $this->coOwnerBuilder->buildSharedEmailsSubquery(
                $state['sharedTable'],
                $alias,
                "{$aliases->subAlias}_se",
                ":{$paramPrefix}_semail",
                $smodParam
            );
        }

        return $clauses;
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
