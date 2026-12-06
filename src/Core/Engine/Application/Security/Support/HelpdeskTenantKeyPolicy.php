<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Single source of truth for the column that carries the owning company of a Helpdesk record.
 *
 * Tenant-scoped Helpdesk modules reference their company through `company_id`. The `companies` module has no such
 * column because the row itself is the tenant, so its primary key is the tenant key. Every isolation check (grid
 * filter, record read/write assertion, `canRecord`) must resolve the key through this policy; treating a missing
 * `company_id` as "not tenant-scoped" exposed every client company to any Helpdesk customer (#53).
 *
 * @package App\Core\Engine\Application\Security\Support
 */
final class HelpdeskTenantKeyPolicy
{
    public const string COMPANY_COLUMN = 'company_id';
    public const string SELF_KEY_COLUMN = 'id';

    /** Modules whose own primary key is the tenant (company) identifier. */
    private const array SELF_KEYED_MODULES = ['companies'];

    /**
     * @return string|null `company_id`, `id` for a self-keyed tenant module, or NULL when the module is shared by
     *                     all Helpdesk companies (no tenant key).
     */
    public static function tenantColumn(string $moduleName, bool $hasCompanyIdColumn): ?string
    {
        if ($hasCompanyIdColumn) {
            return self::COMPANY_COLUMN;
        }

        return self::isSelfKeyed($moduleName) ? self::SELF_KEY_COLUMN : null;
    }

    public static function isSelfKeyed(string $moduleName): bool
    {
        $dot = strrpos($moduleName, '.');
        $bare = strtolower(trim($dot === false ? $moduleName : substr($moduleName, $dot + 1)));

        return in_array($bare, self::SELF_KEYED_MODULES, true);
    }

    /**
     * Fail-closed ownership check of a record snapshot for a company-scoped Helpdesk actor.
     *
     * @param array<string, mixed> $record
     */
    public static function recordBelongsToCompany(string $moduleName, array $record, int $actorCompanyId): bool
    {
        $column = self::tenantColumn($moduleName, array_key_exists(self::COMPANY_COLUMN, $record));

        return $column === null || (int) ($record[$column] ?? 0) === $actorCompanyId;
    }
}
