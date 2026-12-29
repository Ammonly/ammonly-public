<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Enforces fail-closed CBAC (`canView` + `canRecord`) and Helpdesk `company_id` isolation
 * across all timeline activity sources (`comments`, `calendar`, `checklist`, `emails`, `audit`).
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordTimelineSecurityFilter
{
    public const array OPTIONAL_SECURITY_COLUMNS = RecordSecurityRowReader::SECURITY_COLUMNS;

    public function canViewModule(?PermissionContext $context, ?PermissionGuard $guard, string $moduleName): bool
    {
        return $context !== null
            && $context->isAuthenticated()
            && $guard !== null
            && $moduleName !== ''
            && $guard->canView($context, 'module', $moduleName);
    }

    /**
     * Verifies parent record authorization against the parent physical table of the active tier.
     * Fails closed: an unresolved, missing or unreadable parent table denies access instead of skipping the check.
     */
    public function canAccessParentRecord(
        ?PDO $pdo,
        ?string $parentTable,
        string $moduleName,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): bool {
        $hasTable = $parentTable !== null
            && $pdo !== null
            && SqlTableSchemaHelper::getTableColumns($pdo, $parentTable) !== [];
        if (!$hasTable) {
            return false;
        }
        $row = (new RecordSecurityRowReader())->fetch($pdo, $parentTable, $recordId);
        if ($row === null || (int) ($row['special_access'] ?? 1) !== 1) {
            return false;
        }

        return $guard->canRecord($context, $row + ['module_name' => $moduleName], 'read');
    }

    /**
     * Builds optional Helpdesk `company_id` SQL filter suffix. Returns `null` when actor must fail closed.
     *
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     */
    public function buildHelpdeskCompanySuffix(
        string $prefix,
        array $cols,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$params,
    ): ?string {
        $isCompanyIsolated = TierAccessPolicy::hasCompanyIsolationForPrefix($prefix)
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        if (!$isCompanyIsolated || $guard->canView($context, 'all_companies', $moduleName)) {
            return '';
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return null;
        }
        $suffix = '';
        if (isset($cols['company_id'])) {
            $params[':tl_hd_cid'] = $context->actorCompanyId;
            $suffix = ' AND `company_id` = :tl_hd_cid';
        }

        return $suffix;
    }

    /**
     * Filters source rows via `special_access = 1`, Helpdesk `company_id`, and `PermissionGuard::canRecord()`.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function filterAuthorizedRows(
        array $rows,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        return array_values(array_filter(
            $rows,
            static fn(array $r): bool => ((int) ($r['special_access'] ?? 1) === 1)
                && $guard->canRecord($context, $r + ['module_name' => $moduleName], 'read')
        ));
    }
}
