<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use PDO;

/**
 * SecurityFilterClauseBuilder.
 *
 * Builds SQL security and ownership filter clauses honoring `SharingFieldPolicy`
 * (`owner`, `co_owners`, `shared_with`) and dedicated co-owner / shared-email tables.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class SecurityFilterClauseBuilder
{
    private CoOwnerClauseBuilder $coOwnerBuilder;
    private OwnerScopeClauseBuilder $ownerScopeBuilder;

    public function __construct(
        ?CoOwnerClauseBuilder $coOwnerBuilder = null,
        ?OwnerScopeClauseBuilder $ownerScopeBuilder = null,
        ?PDO $pdo = null,
    ) {
        $this->coOwnerBuilder = $coOwnerBuilder ?? new CoOwnerClauseBuilder($pdo);
        $this->ownerScopeBuilder = $ownerScopeBuilder ?? new OwnerScopeClauseBuilder($this->coOwnerBuilder);
    }

    public function resolveCoOwnersTable(ModuleMetadata $module): string
    {
        return $this->coOwnerBuilder->resolveTable($module);
    }

    /**
     * Builds SQL condition for modules operating strictly in direct owner-only scope.
     *
     * @param ModuleMetadata       $module  Module metadata.
     * @param PermissionContext    $context Security context.
     * @param array<string, mixed> $params  Accumulated query parameters.
     * @return string Direct owner SQL condition.
     */
    public function buildDirectOwnerOnlyCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
    ): string {
        $parts = $this->buildDirectVectors($module, $context, $params, 'dir_owner', '_co_dir');
        if ($parts === []) {
            return '1 = 0';
        }

        return '(' . implode(' OR ', $parts) . ')';
    }

    /**
     * Builds SQL condition for public modules to protect records marked as HIDDEN (0).
     *
     * @param array<string, mixed> $params
     */
    public function buildPublicModuleHiddenProtectionCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        string $accessCol = 'special_access',
        bool $hasOwner = true,
    ): string {
        return $this->buildHiddenScopeCondition($module, $context, $params, 'act_h', '_co_h', $accessCol, $hasOwner);
    }

    /**
     * Builds SQL condition for status count queries on public modules to protect HIDDEN (0) records.
     *
     * @param array<string, mixed> $params
     */
    public function buildStatusCountsHiddenCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        string $accessCol = 'special_access',
        bool $hasOwner = true,
    ): string {
        return $this->buildHiddenScopeCondition(
            $module,
            $context,
            $params,
            'cnt_h',
            '_co_h_cnt',
            $accessCol,
            $hasOwner
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    public function buildOwnerCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        string $accessCol = 'special_access',
    ): string {
        return $this->ownerScopeBuilder->buildCondition(
            $module,
            $context,
            $params,
            new OwnerScopeAliases('actor', 'act', '_co_rel', '_acc', $accessCol)
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    public function buildStatusCountsOwnerCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        string $accessCol = 'special_access',
    ): string {
        return $this->ownerScopeBuilder->buildCondition(
            $module,
            $context,
            $params,
            new OwnerScopeAliases('cnt_actor', 'cnt_act', '_co_rel_cnt', '_acc_cnt', $accessCol)
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildHiddenScopeCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        string $prefix,
        string $subAlias,
        string $accessCol,
        bool $hasOwner = true,
    ): string {
        $alias = $module->tableAlias;
        if (!$hasOwner) {
            return sprintf('(`%s`.`%s` = 1 OR `%s`.`%s` IS NULL)', $alias, $accessCol, $alias, $accessCol);
        }

        $vectors = $this->buildDirectVectors($module, $context, $params, $prefix, $subAlias);
        if ($vectors === []) {
            return sprintf('(`%s`.`%s` = 1 OR `%s`.`%s` IS NULL)', $alias, $accessCol, $alias, $accessCol);
        }

        return sprintf(
            '((`%s`.`%s` = 1 OR `%s`.`%s` IS NULL) OR ((`%s`.`%s` IN (2, 3)) AND (%s)))',
            $alias,
            $accessCol,
            $alias,
            $accessCol,
            $alias,
            $accessCol,
            implode(' OR ', $vectors)
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private function buildDirectVectors(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        string $prefix,
        string $subAlias,
    ): array {
        $alias = $module->tableAlias;
        $policy = $this->coOwnerBuilder->resolveSharingPolicy($module, $context->actorTierId);
        $hasOwnerType = $this->coOwnerBuilder->hasOwnerTypeColumn($module);
        $parts = [];

        if ($policy->enableOwner) {
            $this->appendDirectOwnerVectors($alias, $context, $hasOwnerType, $prefix, $params, $parts);
        }

        if ($policy->enableCoOwners) {
            $this->appendDirectCoOwnerVectors($module, $context, $alias, $prefix, $subAlias, $params, $parts);
        }

        if ($policy->enableSharedWith && $context->actorEmail !== null && trim($context->actorEmail) !== '') {
            $sharedTable = $this->coOwnerBuilder->resolveSharedEmailsTable($module);
            if ($sharedTable !== '') {
                $params[":{$prefix}_semail"] = strtolower(trim($context->actorEmail));
                $params[":{$prefix}_smod"] = $module->name;
                $parts[] = $this->coOwnerBuilder->buildSharedEmailsSubquery(
                    $sharedTable,
                    $alias,
                    "{$subAlias}_se",
                    ":{$prefix}_semail",
                    ":{$prefix}_smod"
                );
            }
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string>         $parts
     */
    private function appendDirectOwnerVectors(
        string $alias,
        PermissionContext $context,
        bool $hasOwnerType,
        string $prefix,
        array &$params,
        array &$parts,
    ): void {
        $params[":{$prefix}_uid1"] = $context->actorUserId;
        $parts[] = $hasOwnerType
            ? sprintf(
                "((`%s`.`owner_type` = 'user' OR `%s`.`owner_type` IS NULL) AND `%s`.`owner` = :%s_uid1)",
                $alias,
                $alias,
                $alias,
                $prefix
            )
            : sprintf('(`%s`.`owner` = :%s_uid1)', $alias, $prefix);
        if (!$hasOwnerType || $context->actorStructureIds === []) {
            return;
        }
        $structPh = [];
        foreach ($context->actorStructureIds as $idx => $sid) {
            $pName = ":{$prefix}_sid_{$idx}";
            $structPh[] = $pName;
            $params[$pName] = $sid;
        }
        $parts[] = sprintf(
            "(`%s`.`owner_type` = 'structure' AND `%s`.`owner` IN (%s))",
            $alias,
            $alias,
            implode(', ', $structPh)
        );
    }

    /**
     * @param array<string, mixed> $params
     * @param list<string>         $parts
     */
    private function appendDirectCoOwnerVectors(
        ModuleMetadata $module,
        PermissionContext $context,
        string $alias,
        string $prefix,
        string $subAlias,
        array &$params,
        array &$parts,
    ): void {
        $coTable = $this->resolveCoOwnersTable($module);
        $params[":{$prefix}_uid2"] = $context->actorUserId;
        $modParam = str_ends_with($coTable, 'core_record_co_owners') ? ":{$prefix}_mod" : null;
        if ($modParam !== null) {
            $params[$modParam] = $module->name;
        }
        if ($this->coOwnerBuilder->hasCoOwnersColumn($module)) {
            if ($this->coOwnerBuilder->isSqliteDriver()) {
                $params[":{$prefix}_uid_txt"] = (string) $context->actorUserId;
                $parts[] = sprintf(
                    '(`%s`.`co_owners` IS NOT NULL AND json_valid(`%s`.`co_owners`) AND EXISTS ('
                    . 'SELECT 1 FROM json_each(`%s`.`co_owners`) '
                    . 'WHERE TRIM(CAST(value AS TEXT)) = :%s_uid_txt))',
                    $alias,
                    $alias,
                    $alias,
                    $prefix
                );
            } else {
                $params[":{$prefix}_json"] = (string) json_encode($context->actorUserId);
                $parts[] = sprintf(
                    '(`%s`.`co_owners` IS NOT NULL AND JSON_CONTAINS(`%s`.`co_owners`, :%s_json))',
                    $alias,
                    $alias,
                    $prefix
                );
            }
        }
        $parts[] = $this->coOwnerBuilder->buildSubquery($coTable, $alias, $subAlias, ":{$prefix}_uid2", $modParam);
    }
}
