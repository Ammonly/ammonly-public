<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Enricher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\TemplateRowSecurityFilter;
use App\Core\Template\Domain\Repository\TemplateEnrichmentReadRepositoryInterface;

/**
 * Enriches logistics document records (`PZ`, `WZ`, `PW`, `RW`, `ZW`, `MW`, `MP`, `purchase_orders`)
 * with supplier, warehouse, source/target warehouse, and organizational unit variables under CBAC.
 */
final readonly class TemplateLogisticsEnricher
{
    private const string MODULE_COMPANIES = 'companies';
    private const string MODULE_WAREHOUSES = 'warehouses';
    private const string MODULE_STRUCTURE = 'structure';

    private string $tablePrefix;

    public function __construct(
        private ?TemplateEnrichmentReadRepositoryInterface $repository,
        string $tablePrefix,
    ) {
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    public function enrich(
        array $recordData,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        if (
            $this->repository === null
            || ($context !== null && (!$context->isAuthenticated() || $guard === null))
        ) {
            return $recordData;
        }

        $recordData = $this->enrichSupplier($recordData, $context, $guard);
        $recordData = $this->enrichWarehouseSlot($recordData, 'warehouse_id', 'warehouse', $context, $guard);
        $recordData = $this->enrichWarehouseSlot(
            $recordData,
            'source_warehouse_id',
            'source_warehouse',
            $context,
            $guard
        );
        $recordData = $this->enrichWarehouseSlot(
            $recordData,
            'target_warehouse_id',
            'target_warehouse',
            $context,
            $guard
        );

        return $this->enrichStructure($recordData, $context, $guard);
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    private function enrichSupplier(
        array $recordData,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        $supplierId = (int) ($recordData['supplier_id'] ?? 0);
        $row = $this->fetchAuthorizedRow(
            self::MODULE_COMPANIES,
            'mod_companies_records',
            [
                'name', 'short_name', 'tax_identifier', 'email', 'phone',
                'address_street', 'address_building_number', 'address_postal_code', 'address_city',
            ],
            $supplierId,
            $context,
            $guard,
        );
        if ($row === null) {
            return $recordData;
        }

        $name = (string) ($row['name'] ?? '');
        $short = (string) ($row['short_name'] ?? '');
        $tax = (string) ($row['tax_identifier'] ?? '');
        $addr = $this->formatAddress($row);

        $recordData['supplier_name'] = $name;
        $recordData['supplier_short_name'] = $short !== '' ? $short : $name;
        $recordData['supplier_nip'] = $tax;
        $recordData['supplier_tax_id'] = $tax;
        $recordData['supplier_address'] = $addr;
        $recordData['supplier_email'] = (string) ($row['email'] ?? '');
        $recordData['supplier_phone'] = (string) ($row['phone'] ?? '');
        if (empty($recordData['counterparty_name'])) {
            $recordData['counterparty_name'] = $name;
            $recordData['counterparty_short_name'] = $recordData['supplier_short_name'];
        }

        return $recordData;
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    private function enrichWarehouseSlot(
        array $recordData,
        string $idKey,
        string $prefix,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        $warehouseId = (int) ($recordData[$idKey] ?? 0);
        $row = $this->fetchAuthorizedRow(
            self::MODULE_WAREHOUSES,
            'mod_warehouses_records',
            [
                'warehouse_code', 'name', 'phone', 'email',
                'address_street', 'address_building_number', 'address_postal_code', 'address_city',
            ],
            $warehouseId,
            $context,
            $guard,
        );
        if ($row === null) {
            return $recordData;
        }

        $recordData[$prefix . '_name'] = (string) ($row['name'] ?? '');
        $recordData[$prefix . '_code'] = (string) ($row['warehouse_code'] ?? '');
        $recordData[$prefix . '_address'] = $this->formatAddress($row);
        $recordData[$prefix . '_phone'] = (string) ($row['phone'] ?? '');
        $recordData[$prefix . '_email'] = (string) ($row['email'] ?? '');

        return $recordData;
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    private function enrichStructure(
        array $recordData,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        $structureId = (int) ($recordData['structure_id'] ?? 0);
        $row = $this->fetchAuthorizedRow(
            self::MODULE_STRUCTURE,
            'mod_structure_records',
            ['name'],
            $structureId,
            $context,
            $guard,
        );
        if ($row === null) {
            return $recordData;
        }

        $name = (string) ($row['name'] ?? '');
        $recordData['structure_name'] = $name;
        $recordData['department_name'] = $name;

        return $recordData;
    }

    /**
     * @param list<string> $columns
     * @return array<string, mixed>|null
     */
    private function fetchAuthorizedRow(
        string $module,
        string $tableSuffix,
        array $columns,
        int $recordId,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): ?array {
        $actorCompanyId = $context?->actorCompanyId;
        $companyMismatch = $module === self::MODULE_COMPANIES
            && $actorCompanyId !== null
            && $actorCompanyId > 0
            && $recordId !== $actorCompanyId;
        $denied = $recordId <= 0
            || $this->repository === null
            || $companyMismatch
            || ($context !== null && $guard !== null && !$guard->canView($context, $module, $module));
        if ($denied) {
            return null;
        }

        $row = $this->repository->fetchCounterpartyRow($this->tablePrefix . $tableSuffix, $columns, $recordId);
        $expectedCo = ($actorCompanyId !== null && $actorCompanyId > 0) ? $actorCompanyId : null;

        $accessible = $row !== null
            && TemplateRowSecurityFilter::isRowAccessible($row, $module, $context, $guard, $expectedCo);

        return $accessible
            ? TemplateRowSecurityFilter::filterRowFields($row, $module, $context, $guard)
            : null;
    }

    /** @param array<string, mixed> $row */
    private function formatAddress(array $row): string
    {
        $streetPart = trim(((string) ($row['address_street'] ?? '')) . ' '
            . ((string) ($row['address_building_number'] ?? '')));
        $cityPart = trim(((string) ($row['address_postal_code'] ?? '')) . ' '
            . ((string) ($row['address_city'] ?? '')));

        return implode(', ', array_values(array_filter([$streetPart, $cityPart], static fn(string $p) => $p !== '')));
    }
}
