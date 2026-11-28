<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Checkout\Application\Service\ShopInputSanitizer;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopPortalErpRepository;
use PDO;

/**
 * Manages saved customer shipping & billing `<AddressCard>` records (`s_mod_customer_addresses_records`)
 * and internal B2B NIP/VAT company directory autofill (`s_mod_companies_records` / `c_mod_companies_records`).
 */
final readonly class ShopCustomerAddressBookService
{
    private SqlShopPortalErpRepository $repository;

    public function __construct(
        PDO $pdo,
        ?SqlShopPortalErpRepository $repository = null
    ) {
        $this->repository = $repository ?? new SqlShopPortalErpRepository($pdo);
    }

    /** @return list<array<string, mixed>> */
    public function listAddresses(int $userId): array
    {
        return $this->repository->fetchCustomerAddresses($userId);
    }

    /** @return ?array<string, mixed> */
    public function resolveDefaultShippingAddress(int $userId): ?array
    {
        foreach ($this->listAddresses($userId) as $row) {
            if (($row['address_type'] ?? 'shipping') === 'shipping') {
                return $row;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    public function saveAddress(int $userId, array $data): int
    {
        $country = strtoupper(substr(trim((string) ($data['country_code'] ?? $data['country'] ?? 'PL')), 0, 2)) ?: 'PL';
        $isDefault = !empty($data['is_default']) ? 1 : 0;

        return $this->repository->insertCustomerAddress($userId, $isDefault, [
            ':uid'  => $userId,
            ':lbl'  => ShopInputSanitizer::sanitizeText((string) ($data['label'] ?? 'Primary'), 64) ?: 'Primary',
            ':type' => ($data['address_type'] ?? 'shipping') === 'billing' ? 'billing' : 'shipping',
            ':fn'   => ShopInputSanitizer::sanitizeText((string) ($data['first_name'] ?? ''), 64),
            ':ln'   => ShopInputSanitizer::sanitizeText((string) ($data['last_name'] ?? ''), 64),
            ':ph'   => ShopInputSanitizer::sanitizePhone((string) ($data['phone'] ?? '')),
            ':cmp'  => ShopInputSanitizer::sanitizeText((string) ($data['company_name'] ?? ''), 255) ?: null,
            ':vat'  => ShopInputSanitizer::sanitizeText((string) ($data['vat_id'] ?? ''), 32) ?: null,
            ':str'  => ShopInputSanitizer::sanitizeText((string) ($data['street'] ?? ''), 128),
            ':bld'  => ShopInputSanitizer::sanitizeText((string) ($data['building_number'] ?? ''), 32) ?: null,
            ':zip'  => ShopInputSanitizer::sanitizePostalCode((string) ($data['postal_code'] ?? ''), $country),
            ':cit'  => ShopInputSanitizer::sanitizeText((string) ($data['city'] ?? ''), 64),
            ':cnt'  => $country,
            ':lck'  => ShopInputSanitizer::sanitizeText((string) ($data['paczkomat_code'] ?? ''), 16) ?: null,
            ':def'  => $isDefault,
        ]);
    }

    /** @return ?array<string, string> */
    public function lookupCompanyByNip(string $rawNip): ?array
    {
        $clean = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $rawNip) ?? '');
        $digitsOnly = preg_replace('/^PL/', '', $clean) ?? $clean;
        if (strlen($digitsOnly) < 8) {
            return null;
        }
        $row = $this->repository->findShopCompanyByVatIds($clean, $digitsOnly);

        return is_array($row) ? [
            'company_name' => (string) $row['company_name'],
            'vat_id'       => (string) $row['vat_id'],
            'street'       => (string) ($row['street'] ?? ''),
            'postal_code'  => (string) ($row['postal_code'] ?? ''),
            'city'         => (string) ($row['city'] ?? ''),
            'country_code' => (string) ($row['country_code'] ?? 'PL'),
        ] : null;
    }
}
