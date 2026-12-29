<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Checkout\Application\Service\CmsInputSanitizer;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsPortalErpRepository;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Panel\Automation\Integrations\Application\Service\EntityRegistryLookupService;
use PDO;

/**
 * Manages saved customer shipping & billing `<AddressCard>` records (`s_mod_customer_addresses_records`)
 * and B2B VAT/NIP company directory autofill backed by local `s_mod_companies_records` cache plus
 * active `#80 Integrations` drivers (`gus_bir1`, `mf_whitelist`, `vies_vat` on `s_mod_integrations_records`).
 */
final readonly class CmsCustomerAddressBookService
{
    private SqlCmsPortalErpRepository $repository;
    private EntityRegistryLookupService $registryLookup;

    public function __construct(
        PDO $pdo,
        ?SqlCmsPortalErpRepository $repository = null,
        ?EntityRegistryLookupService $registryLookup = null
    ) {
        $shopPrefix = CmsTierContext::prefix();
        $this->repository = $repository ?? new SqlCmsPortalErpRepository($pdo, $shopPrefix);
        $this->registryLookup = $registryLookup ?? new EntityRegistryLookupService($pdo, tablePrefix: $shopPrefix);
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
        $rawCountry = trim((string) ($data['country_code'] ?? $data['country'] ?? ''));
        $country = strtoupper(substr($rawCountry, 0, 2));
        $isDefault = !empty($data['is_default']) ? 1 : 0;
        $rawLocker = (string) ($data['locker_code'] ?? $data['parcel_locker_code'] ?? '');

        return $this->repository->insertCustomerAddress($userId, $isDefault, [
            ':uid'  => $userId,
            ':lbl'  => CmsInputSanitizer::sanitizeText((string) ($data['label'] ?? 'Primary'), 64) ?: 'Primary',
            ':type' => ($data['address_type'] ?? 'shipping') === 'billing' ? 'billing' : 'shipping',
            ':fn'   => CmsInputSanitizer::sanitizeText((string) ($data['first_name'] ?? ''), 64),
            ':ln'   => CmsInputSanitizer::sanitizeText((string) ($data['last_name'] ?? ''), 64),
            ':ph'   => CmsInputSanitizer::sanitizePhone((string) ($data['phone'] ?? '')),
            ':cmp'  => CmsInputSanitizer::sanitizeText((string) ($data['company_name'] ?? ''), 255) ?: null,
            ':vat'  => CmsInputSanitizer::sanitizeText((string) ($data['vat_id'] ?? ''), 32) ?: null,
            ':str'  => CmsInputSanitizer::sanitizeText((string) ($data['street'] ?? ''), 128),
            ':bld'  => CmsInputSanitizer::sanitizeText((string) ($data['building_number'] ?? ''), 32) ?: null,
            ':zip'  => CmsInputSanitizer::sanitizePostalCode((string) ($data['postal_code'] ?? ''), $country),
            ':cit'  => CmsInputSanitizer::sanitizeText((string) ($data['city'] ?? ''), 64),
            ':cnt'  => $country,
            ':lck'  => CmsInputSanitizer::sanitizeText($rawLocker, 16) ?: null,
            ':def'  => $isDefault,
        ]);
    }

    /** @return ?array<string, string> */
    public function lookupCompanyByNip(string $rawNip): ?array
    {
        $clean = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $rawNip) ?? '');
        $digitsOnly = preg_replace('/^[A-Z]{2}/', '', $clean) ?? $clean;
        if (strlen($digitsOnly) < 8) {
            return null;
        }
        $row = $this->repository->findShopCompanyByVatIds($clean, $digitsOnly);
        if (is_array($row)) {
            return [
                'company_name' => (string) $row['company_name'],
                'vat_id'       => (string) $row['vat_id'],
                'street'       => (string) ($row['street'] ?? ''),
                'postal_code'  => (string) ($row['postal_code'] ?? ''),
                'city'         => (string) ($row['city'] ?? ''),
                'country_code' => (string) ($row['country_code'] ?? ''),
            ];
        }

        return $this->lookupCompanyInExternalRegistry($clean);
    }

    /** @return ?array<string, string> */
    private function lookupCompanyInExternalRegistry(string $clean): ?array
    {
        $live = $this->registryLookup->lookupForModule('companies', $clean);
        $canonical = is_array($live['canonical'] ?? null) ? $live['canonical'] : null;
        if (empty($live['matched']) || $canonical === null) {
            return null;
        }

        return [
            'company_name' => (string) ($canonical['legal_name'] ?? ''),
            'vat_id'       => (string) ($canonical['tax_identifier'] ?? $clean),
            'street'       => (string) ($canonical['street'] ?? ''),
            'postal_code'  => (string) ($canonical['postal_code'] ?? ''),
            'city'         => (string) ($canonical['city'] ?? ''),
            'country_code' => (string) ($canonical['country_code'] ?? ''),
        ];
    }
}
