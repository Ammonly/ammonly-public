<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;
use PDOException;

/**
 * Executes the schema-aware prioritized lookup for the Shop organizational structure node
 * (`s_mod_structure_records`) supplying storefront identity, registration numbers, and logo.
 *
 * @package App\Modules\Cms\Start\Settings\Infrastructure\Repository
 */
final readonly class SqlCmsStructureIdentityQuery
{
    private const array SELECT_COLUMNS = [
        'id', 'parent_id', 'name', 'code', 'structure_type', 'logo',
        'address_street', 'address_building_number', 'address_apartment_number',
        'address_postal_code', 'address_city', 'address_country',
        'tax_identifier', 'krs_number', 'regon_number', 'bdo_number',
        'invoice_bank_accounts_json', 'email', 'phone', 'website',
        'sort_order', 'is_storefront_default',
    ];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /**
     * Fetches the winning active structure row for storefront identity resolution.
     *
     * Priority: `is_storefront_default DESC` (when column exists), top root node
     * (`parent_id IS NULL OR parent_id = 0`), `structure_type IN ('headquarters', 'company')`,
     * `sort_order ASC`, `id ASC`.
     *
     * @return array<string, mixed>|null
     */
    public function fetch(?string $structureTable = null): ?array
    {
        $resolvedTable = $structureTable !== null && trim($structureTable) !== ''
            ? $structureTable
            : $this->tablePrefix . 'mod_structure_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $resolvedTable);
        $selectSql = $this->buildSelectColumnsSql($cols);
        if ($selectSql === '') {
            return null;
        }

        $safeTable = SqlIdentifierValidator::quote($resolvedTable);
        $whereSql = $this->buildWhereSql($cols);
        $orderSql = $this->buildOrderSql($cols);

        try {
            $stmt = $this->pdo->query("SELECT {$selectSql} FROM {$safeTable} {$whereSql} {$orderSql} LIMIT 1");
            /** @var array<string, mixed>|false $row */
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlCmsStructureIdentityQuery] fetch error: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed> $cols */
    private function buildSelectColumnsSql(array $cols): string
    {
        if ($cols === []) {
            return '';
        }
        $selected = [];
        foreach (self::SELECT_COLUMNS as $col) {
            if (isset($cols[$col]) && SqlIdentifierValidator::isValid($col)) {
                $selected[] = '`' . $col . '`';
            }
        }

        return implode(', ', $selected);
    }

    /** @param array<string, mixed> $cols */
    private function buildWhereSql(array $cols): string
    {
        $conditions = [];
        if (isset($cols['special_access'])) {
            $conditions[] = '`special_access` = 1';
        }
        if (isset($cols['status'])) {
            $conditions[] = "`status` = 'active'";
        }

        return $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';
    }

    /** @param array<string, mixed> $cols */
    private function buildOrderSql(array $cols): string
    {
        $parts = [];
        if (isset($cols['is_storefront_default'])) {
            $parts[] = '`is_storefront_default` DESC';
        }
        if (isset($cols['parent_id'])) {
            $parts[] = 'CASE WHEN `parent_id` IS NULL OR `parent_id` = 0 THEN 0 ELSE 1 END ASC';
        }
        if (isset($cols['structure_type'])) {
            $parts[] = "CASE WHEN `structure_type` IN ('headquarters', 'company') THEN 0 ELSE 1 END ASC";
        }
        if (isset($cols['sort_order'])) {
            $parts[] = '`sort_order` ASC';
        }
        $parts[] = '`id` ASC';

        return 'ORDER BY ' . implode(', ', $parts);
    }
}
