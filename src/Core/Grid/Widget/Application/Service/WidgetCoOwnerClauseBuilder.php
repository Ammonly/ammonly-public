<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Builds validated SQL owner/co-owner WHERE conditions and resolves co-owner tables for widget aggregations.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final class WidgetCoOwnerClauseBuilder
{
    private const string TABLE_CENTRAL_CO_OWNERS = 'core_record_co_owners';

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
        CoOwnerTableResolver::clearTableCache();
    }

    /**
     * Appends SQL condition matching primary owner or assigned co-owners and structure.
     *
     * @param list<string>         &$extraWhere
     * @param array<string, mixed> &$queryParams
     */
    public function appendCoOwnerCondition(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$extraWhere,
        array &$queryParams
    ): void {
        $alias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $structIds = $context->actorStructureIds;
        $target = $this->resolveCoOwnersTarget($module);

        $queryParams[':curr_actor_uid1'] = $context->actorUserId;
        $queryParams[':curr_actor_uid2'] = $context->actorUserId;
        $modPlaceholder = null;
        if (!$target['isDedicated']) {
            $modPlaceholder = ':curr_actor_mod';
            $queryParams[$modPlaceholder] = $module->name;
        }

        $coTable = SqlIdentifierValidator::assertIdentifier($target['table'], 'co_owners_table');
        $resolver = new CoOwnerTableResolver($this->pdo);
        $supportsStructures = $resolver->hasColumn($coTable, 'owner_type')
            && $resolver->hasColumn($coTable, 'structure_id');

        $structIn = null;
        if ($structIds !== [] && $supportsStructures) {
            $structPlaceholders = [];
            foreach ($structIds as $sIdx => $sId) {
                $pName = ':curr_act_sid_' . $sIdx;
                $structPlaceholders[] = $pName;
                $queryParams[$pName] = $sId;
            }
            $structIn = implode(', ', $structPlaceholders);
        }

        $existsSql = (new CoOwnerClauseBuilder($this->pdo))->buildSubquery(
            coTable: $coTable,
            parentAlias: $alias,
            subAlias: '_co_wid',
            userIdPlaceholder: ':curr_actor_uid2',
            modPlaceholder: $modPlaceholder,
            structIn: $structIn
        );
        $extraWhere[] = sprintf('((`%s`.`owner` = :curr_actor_uid1) OR %s)', $alias, $existsSql);
    }

    /**
     * Resolves dedicated co-owners table or falls back to active tier central table.
     *
     * @return array{table: string, isDedicated: bool}
     */
    public function resolveCoOwnersTarget(ModuleMetadata $module): array
    {
        $rawPrefix = TierRegistry::extractTablePrefix($module->tableName)
            ?? $this->tablePrefix
            ?? (new TierPrefixResolver())->resolvePrefix($module->name);
        $prefix = SqlIdentifierValidator::assertIdentifier($rawPrefix, 'table_prefix');
        $isValidTierPrefix = TierRegistry::isValidPrefix($prefix);
        $target = $isValidTierPrefix
            ? (new CoOwnerTableResolver($this->pdo, $prefix, $module->tableName))
                ->resolveTarget($module->name, $prefix, $module->tableName)
            : ['table' => null, 'isDedicated' => false];
        $resolvedTable = $target['table'] ?? ($prefix . self::TABLE_CENTRAL_CO_OWNERS);

        return [
            'table'       => SqlIdentifierValidator::assertIdentifier($resolvedTable, 'co_owners_table'),
            'isDedicated' => $target['isDedicated'],
        ];
    }
}
