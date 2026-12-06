<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Executes security-scoped row queries for ProcessRhythmWidgetRenderer, pushing `special_access = 1`,
 * Helpdesk `company_id` isolation, and owner/co-owner security predicates into SQL WHERE before LIMIT 60.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class ProcessRhythmRowQueryService
{
    private const int ROW_LIMIT = 60;
    private const string TABLE_ALIAS = 't';

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Fetches up to 60 most-recent accessible rows for a process-enabled module.
     *
     * @param array<string, mixed> $cols
     * @param list<string>         $selectCols
     * @return list<array<string, mixed>>
     */
    public function queryScopedModuleRows(
        string $modName,
        string $table,
        array $cols,
        array $selectCols,
        PermissionContext $context,
        PermissionGuard $guard
    ): array {
        $whereParts = [];
        $params = [];
        if (isset($cols['special_access'])) {
            $whereParts[] = '`t`.`special_access` = 1';
        }

        if (
            !$context->isAuthenticated()
            || !$this->appendHelpdeskCompanyPredicate($modName, $cols, $context, $guard, $whereParts, $params)
        ) {
            return [];
        }

        $this->appendOwnerSecurityPredicate($modName, $table, $cols, $context, $guard, $whereParts, $params);

        $unique = array_values(array_unique($selectCols));
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, '`t`');
        $selectExprs = [];
        foreach ($unique as $c) {
            if ($c === CoOwnerSnapshotColumn::COLUMN) {
                if ($coExpr !== null) {
                    $selectExprs[] = $coExpr;
                } elseif (isset($cols[CoOwnerSnapshotColumn::COLUMN])) {
                    $selectExprs[] = '`t`.' . SqlIdentifierValidator::quote($c);
                }
            } else {
                $selectExprs[] = '`t`.' . SqlIdentifierValidator::quote($c);
            }
        }
        $colSql = implode(', ', $selectExprs);
        $whereSql = $whereParts !== [] ? (' WHERE ' . implode(' AND ', $whereParts)) : '';
        $sql = sprintf(
            'SELECT %s FROM %s AS `t`%s ORDER BY `t`.`id` DESC LIMIT %d',
            $colSql,
            SqlIdentifierValidator::quote($table),
            $whereSql,
            self::ROW_LIMIT
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[ProcessRhythmRowQueryService::queryScopedModuleRows] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         &$whereParts
     * @param array<string, mixed> &$params
     * @return bool False when Helpdesk actor lacks a valid company_id (fail closed).
     */
    private function appendHelpdeskCompanyPredicate(
        string $modName,
        array $cols,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$whereParts,
        array &$params
    ): bool {
        if (
            $context->actorTierId !== AppTier::from('helpdesk')->tierId()
            || $guard->canView($context, 'all_companies', $modName)
        ) {
            return true;
        }

        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }

        if ($modName === 'companies') {
            $whereParts[] = '`t`.`id` = :rhythm_hd_cid';
            $params[':rhythm_hd_cid'] = $context->actorCompanyId;
        } elseif (isset($cols['company_id'])) {
            $whereParts[] = '`t`.`company_id` = :rhythm_hd_cid';
            $params[':rhythm_hd_cid'] = $context->actorCompanyId;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         &$whereParts
     * @param array<string, mixed> &$params
     */
    private function appendOwnerSecurityPredicate(
        string $modName,
        string $table,
        array $cols,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$whereParts,
        array &$params
    ): void {
        if (!isset($cols['owner'])) {
            return;
        }

        $moduleMeta = new ModuleMetadata(
            id: 0,
            type: 'crud',
            name: $modName,
            label: $modName,
            routeUrl: '',
            apiEndpoint: '',
            iconClass: '',
            version: '1.0.0',
            isActive: true,
            description: '',
            tableName: $table,
            tableAlias: self::TABLE_ALIAS,
            primaryKey: 'id'
        );

        if (!$guard->shouldApplyOwnerScope($moduleMeta, $context)) {
            return;
        }

        $coOwnerBuilder = new CoOwnerClauseBuilder($this->pdo);
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $userOwnersTable = $coOwnerBuilder->resolveUserOwnersTable($moduleMeta);
        $coOwnersTable = $coOwnerBuilder->resolveTable($moduleMeta);

        if (
            $driver !== 'sqlite'
            && isset($cols['special_access'])
            && $this->tableExists($userOwnersTable)
            && $this->tableExists($coOwnersTable)
        ) {
            $secBuilder = new SecurityFilterClauseBuilder($coOwnerBuilder, null, $this->pdo);
            $whereParts[] = '(' . $secBuilder->buildOwnerCondition($moduleMeta, $context, $params) . ')';

            return;
        }

        $ownerOr = ['`t`.`owner` = :rhythm_owner_id'];
        $params[':rhythm_owner_id'] = $context->actorUserId;

        $coOwnerPart = $coOwnerBuilder
            ->buildTablePredicate($moduleMeta, self::TABLE_ALIAS, 'rhythm_co', $context->actorUserId, $params);
        if ($coOwnerPart !== null) {
            $ownerOr[] = $coOwnerPart;
        }

        $whereParts[] = '(' . implode(' OR ', $ownerOr) . ')';
    }

    private function tableExists(string $tableName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        try {
            $quoted = SqlIdentifierValidator::quote($tableName);

            return $this->pdo->query("SELECT 1 FROM {$quoted} LIMIT 0") !== false;
        } catch (PDOException $e) {
            error_log('[ProcessRhythmRowQueryService::tableExists] ' . $e->getMessage());

            return false;
        }
    }
}
