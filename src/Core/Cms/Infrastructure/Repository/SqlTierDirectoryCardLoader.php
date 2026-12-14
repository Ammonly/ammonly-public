<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Model\DirectoryCardItemDto;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-isolated SQL loader for `directory_cards` records and category article counts,
 * enforcing module CBAC (`canView`), record BOLA (`canRecord`), field security (`canField`),
 * and Helpdesk `company_id` siloing.
 */
final readonly class SqlTierDirectoryCardLoader
{
    private const array CANDIDATE_COLS = [
        'id', 'name', 'formatted_name', 'first_name', 'last_name', 'job_title', 'description',
        'logo_url', 'avatar_url', 'email', 'phone', 'address_city', 'website', 'company_id',
        'owner', 'owner_type', 'created_by', 'shared_with', 'is_shared', 'special_access',
    ];
    private const array MASKABLE_FIELDS = [
        'name', 'formatted_name', 'first_name', 'last_name', 'job_title', 'description',
        'logo_url', 'avatar_url', 'email', 'phone', 'address_city', 'website',
    ];

    public function __construct(
        private PDO $pdo,
        private AppTier $tier,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /** @return list<DirectoryCardItemDto> */
    public function loadCards(
        string $moduleName,
        ?int $actorCompanyId = null,
        ?PermissionContext $permissionContext = null,
    ): array {
        $mod = strtolower(trim($moduleName));
        if (!$this->isModuleAllowed($mod, $permissionContext)) {
            return [];
        }

        $prefix = $this->tier->prefix();
        $modMap = [
            'contacts'  => $prefix . 'mod_contacts_records',
            'companies' => $prefix . 'mod_companies_records',
            'partners'  => $prefix . 'mod_partners_records',
            'suppliers' => $prefix . 'mod_suppliers_records',
            'structure' => $prefix . 'mod_structure_records',
        ];
        $table = $modMap[$mod] ?? null;
        $cols = $table !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        $effCompanyId = $actorCompanyId ?? $permissionContext?->actorCompanyId;
        $canAllCompanies = $this->permissionGuard !== null
            && $permissionContext !== null
            && $this->permissionGuard->canView($permissionContext, 'all_companies', $mod);
        $isoCol = ($table !== null && !$canAllCompanies)
            ? $this->resolveHelpdeskIsolationColumn($table, $cols, $effCompanyId)
            : null;
        $missingIsolation = $this->tier->hasCapability('company_isolation') && !$canAllCompanies && $isoCol === null;
        if ($table === null || $cols === [] || $missingIsolation) {
            return [];
        }

        $rows = $this->queryCandidateRows($table, $cols, $isoCol, $effCompanyId);

        return $this->filterAndHydrateCards($mod, $rows, $permissionContext);
    }

    private function isModuleAllowed(string $mod, ?PermissionContext $ctx): bool
    {
        if ($this->permissionGuard === null) {
            return $ctx === null || $ctx->isAuthenticated();
        }

        return $ctx !== null && $ctx->isAuthenticated() && $this->permissionGuard->canView($ctx, $mod);
    }

    /**
     * @param array<string, mixed> $cols
     * @return list<array<string, mixed>>
     */
    private function queryCandidateRows(
        string $table,
        array $cols,
        ?string $isoCol,
        ?int $effCompanyId,
    ): array {
        $valid = array_values(array_filter(self::CANDIDATE_COLS, static fn(string $c): bool => isset($cols[$c])));
        $selectParts = array_map(SqlIdentifierValidator::quote(...), $valid);
        $qTable = SqlIdentifierValidator::quote($table);
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $coExpr = in_array($driver, ['mysql', 'sqlite'], true)
            ? (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, $qTable)
            : null;
        if ($coExpr !== null) {
            $selectParts[] = $coExpr;
        }
        $select = implode(', ', $selectParts);
        $where = isset($cols['special_access']) ? '`special_access` = 1' : '1 = 1';
        $params = [];
        if ($isoCol !== null) {
            $where .= ' AND ' . SqlIdentifierValidator::quote($isoCol) . ' = :cid';
            $params[':cid'] = $effCompanyId;
        }
        $stmt = $this->pdo->prepare("SELECT {$select} FROM {$qTable} WHERE {$where} ORDER BY `id` ASC LIMIT 100");
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<DirectoryCardItemDto>
     */
    private function filterAndHydrateCards(string $mod, array $rows, ?PermissionContext $ctx): array
    {
        if ($this->permissionGuard === null || $ctx === null) {
            return array_map(self::hydrateDto(...), $rows);
        }

        $cards = [];
        foreach ($rows as $row) {
            if (!$this->permissionGuard->canRecord($ctx, ['module_name' => $mod, 'module' => $mod] + $row, 'read')) {
                continue;
            }
            $masked = $row;
            foreach (self::MASKABLE_FIELDS as $field) {
                if (
                    array_key_exists($field, $masked)
                    && !$this->permissionGuard->canField($ctx, $mod, $field, 'read')
                ) {
                    unset($masked[$field]);
                }
            }
            $cards[] = self::hydrateDto($masked);
        }

        return $cards;
    }

    /** @param array<string, mixed> $cols */
    private function resolveHelpdeskIsolationColumn(string $table, array $cols, ?int $actorCompanyId): ?string
    {
        if (!$this->tier->hasCapability('company_isolation') || $actorCompanyId === null || $actorCompanyId <= 0) {
            return null;
        }
        if ($table === AppTier::helpdesk()->moduleTable('companies')) {
            return 'id';
        }

        return isset($cols['company_id']) ? 'company_id' : null;
    }

    /** @return array<int, int> */
    public function loadCategoryArticleCounts(): array
    {
        $table = $this->tier->prefix() . 'mod_pages_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return [];
        }
        $qTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->query(
            "SELECT `category_id`, COUNT(*) AS `cnt` FROM {$qTable} "
            . 'WHERE `is_active` = 1 AND `special_access` = 1 AND `category_id` IS NOT NULL GROUP BY `category_id`'
        );
        $map = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r['category_id']] = (int) $r['cnt'];
        }

        return $map;
    }

    /** @param array<string, mixed> $row */
    private static function hydrateDto(array $row): DirectoryCardItemDto
    {
        $fallbackName = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
        $title = trim((string) ($row['formatted_name'] ?? $row['name'] ?? $fallbackName));
        $rawImage = $row['logo_url'] ?? $row['avatar_url'] ?? null;

        return new DirectoryCardItemDto(
            id: (int) ($row['id'] ?? 0),
            title: $title !== '' ? $title : '#' . (int) ($row['id'] ?? 0),
            roleOrDepartment: isset($row['job_title']) ? (string) $row['job_title'] : null,
            description: isset($row['description']) ? (string) $row['description'] : null,
            imageUrl: is_scalar($rawImage) && (string) $rawImage !== '' ? (string) $rawImage : null,
            email: isset($row['email']) ? (string) $row['email'] : null,
            phone: isset($row['phone']) ? (string) $row['phone'] : null,
            address: isset($row['address_city']) ? (string) $row['address_city'] : null,
            websiteUrl: isset($row['website']) ? (string) $row['website'] : null,
        );
    }
}
