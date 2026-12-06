<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Map\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Map\Domain\Repository\MapRecordRepositoryInterface;
use App\Modules\Map\Infrastructure\Repository\SqlMapRecordRepository;
use App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Shared fail-close CBAC, tier-isolated table resolution, Helpdesk company isolation,
 * and record ownership scope helper for Map queries and HTMX views.
 */
final class MapAccessGuardHelper
{
    private const string DENY_CLAUSE = ' AND 1 = 0';
    public static function resolveGuard(?PermissionGuard $guard, mixed $db = null): ?PermissionGuard
    {
        if ($guard !== null) {
            return $guard;
        }
        if ($db instanceof PDO) {
            return new PermissionGuard(
                new SqlAccessRepository($db),
                new SqlProfilePermissionRepository($db)
            );
        }

        return null;
    }

    public static function createContextFromStorage(
        ServerRequestInterface $request,
        ?SessionInterface $session,
        mixed $db = null
    ): PermissionContext {
        $pdo = $db instanceof PDO ? $db : null;

        return (new PermissionContextFactory($session, $pdo))->createFromRequest($request);
    }

    public static function requiresAuthenticatedContext(MapRecordRepositoryInterface $repository): bool
    {
        return $repository instanceof SqlMapRecordRepository;
    }

    public static function isAuthLogAllowed(?PermissionContext $context, ?PermissionGuard $guard): bool
    {
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            return false;
        }

        return $context->actorTierId === AppTier::from('panel')->tierId()
            && $guard->canView($context, 'logs_auth', 'logs_auth');
    }

    public static function canViewModule(
        ?PermissionGuard $guard,
        ?PermissionContext $context,
        string $module
    ): bool {
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            return false;
        }
        $canonical = self::normalizeModuleName($module);

        return $guard->canView($context, $module, $module)
            || ($canonical !== $module && $guard->canView($context, $canonical, $canonical));
    }

    /** @param array<string, mixed> $row */
    public static function isRowAuthorized(
        array $row,
        string $module,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): bool {
        if (
            $context === null
            || !$context->isAuthenticated()
            || $guard === null
            || (isset($row['special_access']) && (int) $row['special_access'] !== 1)
        ) {
            return false;
        }
        if (
            $context->actorTierId === AppTier::from('helpdesk')->tierId()
            && !$guard->canTool($context, 'global_record_scope')
        ) {
            $actorCompany = $context->actorCompanyId ?? 0;
            $rowCompany = $module === 'companies'
                ? (int) ($row['id'] ?? 0)
                : (int) ($row['company_id'] ?? 0);
            if ($actorCompany <= 0 || $rowCompany !== $actorCompany) {
                return false;
            }
        }

        return $guard->canRecord($context, $row + ['module_name' => $module], 'read');
    }

    public static function normalizeModuleName(string $module): string
    {
        return $module === 'system_structure' ? 'structure' : $module;
    }

    public static function resolveSpatialTable(string $module, ?PermissionContext $context = null): ?string
    {
        if ($context === null || !$context->isAuthenticated()) {
            return null;
        }
        $tier = AppTier::tryFromTierId($context->actorTierId);
        if ($tier === null) {
            return null;
        }

        return match ($tier) {
            AppTier::from('panel') => match ($module) {
                'structure' => AppTier::panel()->moduleTable('structure'),
                default     => null,
            },
            AppTier::from('helpdesk') => match ($module) {
                'companies' => AppTier::helpdesk()->moduleTable('companies'),
                'contacts'  => AppTier::helpdesk()->moduleTable('contacts'),
                default     => null,
            },
            AppTier::from('crm') => match ($module) {
                'companies' => AppTier::crm()->moduleTable('companies'),
                'partners'  => AppTier::crm()->moduleTable('partners'),
                'contacts'  => AppTier::crm()->moduleTable('contacts'),
                'leads'     => AppTier::crm()->moduleTable('leads'),
                'structure' => AppTier::crm()->moduleTable('structure'),
                default     => null,
            },
            AppTier::from('shop') => null,
            default => in_array($module, ['companies', 'partners', 'contacts', 'leads', 'structure'], true)
                ? $tier->moduleTable($module)
                : null,
        };
    }

    public static function hasColumn(?PDO $pdo, string $table, string $column): bool
    {
        if ($pdo === null) {
            return false;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);

        return $cols === [] || isset($cols[$column]);
    }

    /** @return array{inner: string, sub: string} */
    public static function resolveExtraOwnershipSelect(?PDO $pdo, string $table, bool $enabled): array
    {
        if (!$enabled || $pdo === null) {
            return ['inner' => '', 'sub' => ''];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        $coOwners = (new CoOwnerSnapshotColumn())->expressionForTable($pdo, $table, '`r`');
        $inner = [];
        $sub = [];
        foreach (RecordSecurityRowReader::SECURITY_COLUMNS as $col) {
            if ($col === 'id') {
                continue;
            }
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $inner[] = $coOwners;
                $sub[] = "sub.{$col}";
            } elseif (isset($cols[$col])) {
                $inner[] = "`r`.`{$col}`";
                $sub[] = "sub.{$col}";
            }
        }

        return [
            'inner' => $inner !== [] ? ', ' . implode(', ', $inner) : '',
            'sub'   => $sub !== [] ? ', ' . implode(', ', $sub) : '',
        ];
    }

    /** @param array<string, mixed> $params */
    public static function buildRecordScopeSql(
        ?PDO $pdo,
        SecurityFilterClauseBuilder $securityFilterBuilder,
        string $table,
        string $module,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        array &$params
    ): string {
        if ($context === null || !$context->isAuthenticated() || $guard === null || $pdo === null) {
            return self::DENY_CLAUSE;
        }

        $clauses = [];
        $hdClause = self::resolveHelpdeskCompanyClause($pdo, $table, $module, $context, $guard, $params);
        if ($hdClause === self::DENY_CLAUSE) {
            return self::DENY_CLAUSE;
        }
        if ($hdClause !== null) {
            $clauses[] = $hdClause;
        }

        $ownerClause = self::resolveOwnerScopeClause(
            $pdo,
            $securityFilterBuilder,
            $table,
            $module,
            $context,
            $guard,
            $params
        );
        if ($ownerClause !== null) {
            $clauses[] = $ownerClause;
        }

        return $clauses !== [] ? ' AND ' . implode(' AND ', $clauses) : '';
    }

    /** @param array<string, mixed> $params */
    private static function resolveHelpdeskCompanyClause(
        PDO $pdo,
        string $table,
        string $module,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$params
    ): ?string {
        if (
            $context->actorTierId !== AppTier::from('helpdesk')->tierId()
            || $guard->canTool($context, 'global_record_scope')
        ) {
            return null;
        }
        $actorCompany = $context->actorCompanyId ?? 0;
        if ($actorCompany <= 0) {
            return self::DENY_CLAUSE;
        }
        $params[':map_hd_company_id'] = $actorCompany;
        $col = self::DENY_CLAUSE;
        if ($module === 'companies') {
            $col = '`r`.`id` = :map_hd_company_id';
        } elseif (self::hasColumn($pdo, $table, 'company_id')) {
            $col = '`r`.`company_id` = :map_hd_company_id';
        }

        return $col;
    }

    /** @param array<string, mixed> $params */
    private static function resolveOwnerScopeClause(
        PDO $pdo,
        SecurityFilterClauseBuilder $securityFilterBuilder,
        string $table,
        string $module,
        PermissionContext $context,
        PermissionGuard $guard,
        array &$params
    ): ?string {
        $modMeta = new ModuleMetadata(
            0, 'crud', $module, $module, '/' . $module, '', '', '1.0', true, '', $table, 'r', 'id'
        );
        if (!self::hasColumn($pdo, $table, 'owner') || !$guard->shouldApplyOwnerScope($modMeta, $context)) {
            return null;
        }
        if (!self::canRunSecurityFilterSubqueries($pdo, $table)) {
            $params[':map_owner_uid'] = $context->actorUserId;

            return '`r`.`owner` = :map_owner_uid';
        }

        return $securityFilterBuilder->buildOwnerCondition($modMeta, $context, $params);
    }

    private static function canRunSecurityFilterSubqueries(PDO $pdo, string $table): bool
    {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return true;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower((string) ($table))) ?? AppTier::crm()->prefix();

        return SqlTableSchemaHelper::getTableColumns($pdo, $prefix . 'core_access_user_owners') !== [];
    }
}
