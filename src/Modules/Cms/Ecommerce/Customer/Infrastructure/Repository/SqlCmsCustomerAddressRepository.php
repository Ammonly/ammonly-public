<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * PDO repository handling Shop Customer Address Book (`s_mod_customer_addresses_records`)
 * and local B2B company NIP autofill lookups.
 */
final readonly class SqlCmsCustomerAddressRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = CmsTierContext::prefix($tablePrefix);
    }

    /** @return list<array<string, mixed>> */
    public function fetchCustomerAddresses(int $userId): array
    {
        $addressesTable = $this->addressesTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $addressesTable);
        if ($userId <= 0 || $cols === []) {
            return [];
        }
        $lockerExpr = $this->resolveSelectLockerExpression($cols);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `label`, `address_type`, `first_name`, `last_name`, `phone`, `company_name`, '
            . '`vat_id`, `street`, `building_number`, `postal_code`, `city`, `country_code`, '
            . "{$lockerExpr}, `is_default` "
            . "FROM `{$addressesTable}` "
            . 'WHERE `user_id` = :uid AND `special_access` = 1 '
            . 'ORDER BY `is_default` DESC, `id` DESC LIMIT 12'
        );
        $stmt->execute([':uid' => $userId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $params */
    public function insertCustomerAddress(int $userId, int $isDefault, array $params): int
    {
        $addressesTable = $this->addressesTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $addressesTable);
        if ($userId <= 0 || $cols === []) {
            return 0;
        }
        if ($isDefault === 1) {
            $clr = $this->pdo->prepare(
                "UPDATE `{$addressesTable}` SET `is_default` = 0 WHERE `user_id` = :uid"
            );
            $clr->execute([':uid' => $userId]);
        }
        $lockerCol = isset($cols['locker_code']) ? 'locker_code' : 'parcel_locker_code';
        $ins = $this->pdo->prepare(
            "INSERT INTO `{$addressesTable}` "
            . '(`user_id`, `label`, `address_type`, `first_name`, `last_name`, `phone`, `company_name`, '
            . '`vat_id`, `street`, `building_number`, `postal_code`, `city`, `country_code`, '
            . "`{$lockerCol}`, `is_default`) "
            . 'VALUES (:uid, :lbl, :type, :fn, :ln, :ph, :cmp, :vat, :str, :bld, :zip, :cit, :cnt, :lck, :def)'
        );
        $ins->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $cols */
    private function resolveSelectLockerExpression(array $cols): string
    {
        if (isset($cols['locker_code']) && isset($cols['parcel_locker_code'])) {
            return 'COALESCE(NULLIF(`locker_code`, \'\'), `parcel_locker_code`) AS `locker_code`';
        }
        if (isset($cols['locker_code'])) {
            return '`locker_code`';
        }

        return isset($cols['parcel_locker_code'])
            ? '`parcel_locker_code` AS `locker_code`'
            : 'NULL AS `locker_code`';
    }

    /**
     * Only CRM-curated companies (`is_verified = 1`) are served: a company row self-declared at (guest) checkout
     * carries unverified data and must never be offered to other buyers as VAT ID autofill.
     *
     * @return ?array<string, mixed>
     */
    public function findShopCompanyByVatIds(string $cleanNip, string $digitsOnly): ?array
    {
        $companiesTable = $this->tablePrefix . 'mod_companies_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $companiesTable);
        if (!isset($cols['is_verified'])) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `company_name`, `vat_id`, `street`, `postal_code`, `city`, `country_code` '
            . "FROM `{$companiesTable}` "
            . 'WHERE (`vat_id` = :v1 OR `vat_id` = :v2) AND `special_access` = 1 AND `is_verified` = 1 '
            . 'ORDER BY `id` ASC LIMIT 1'
        );
        $stmt->execute([':v1' => $cleanNip, ':v2' => $digitsOnly]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function addressesTable(): string
    {
        return $this->tablePrefix . 'mod_customer_addresses_records';
    }
}
