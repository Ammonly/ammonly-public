<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\Clause\Filter\CoOwnerClauseBuilder;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Domain\Repository\WidgetMapQueryRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetMapQueryRepository;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use PDO;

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

    private ?PDO $pdo;
    private WidgetMapQueryRepositoryInterface $mapRepository;

    public function __construct(PDO|WidgetMapQueryRepositoryInterface $pdo)
    {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->mapRepository = $pdo instanceof WidgetMapQueryRepositoryInterface
            ? $pdo
            : new SqlWidgetMapQueryRepository($pdo);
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
        PermissionGuard $guard,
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
        $whereSql = $whereParts !== [] ? (' WHERE ' . implode(' AND ', $whereParts)) : '';

        return $this->mapRepository->queryScopedModuleRows($table, $selectCols, $whereSql, $params, self::ROW_LIMIT);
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
        array &$params,
    ): bool {
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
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
        array &$params,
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

        $coOwnerBuilder = $this->pdo !== null ? new CoOwnerClauseBuilder($this->pdo) : null;
        if (
            $coOwnerBuilder !== null
            && !$this->mapRepository->isSqliteDriver()
            && isset($cols['special_access'])
            && $this->mapRepository->isTableReadable($coOwnerBuilder->resolveUserOwnersTable($moduleMeta))
            && $this->mapRepository->isTableReadable($coOwnerBuilder->resolveTable($moduleMeta))
        ) {
            $secBuilder = new SecurityFilterClauseBuilder($coOwnerBuilder, null, $this->pdo);
            $whereParts[] = '(' . $secBuilder->buildOwnerCondition($moduleMeta, $context, $params) . ')';

            return;
        }

        $ownerOr = ['`t`.`owner` = :rhythm_owner_id'];
        $params[':rhythm_owner_id'] = $context->actorUserId;
        $coOwnerPart = $coOwnerBuilder?->buildTablePredicate(
            $moduleMeta,
            self::TABLE_ALIAS,
            'rhythm_co',
            $context->actorUserId,
            $params
        );
        if ($coOwnerPart !== null) {
            $ownerOr[] = $coOwnerPart;
        }
        $whereParts[] = '(' . implode(' OR ', $ownerOr) . ')';
    }
}
