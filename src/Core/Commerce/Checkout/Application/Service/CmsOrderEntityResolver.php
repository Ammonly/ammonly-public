<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\VirtualTierUserProvisioner;
use App\Core\Commerce\Cart\Domain\Model\Cart;
use App\Core\Commerce\Checkout\Domain\Repository\CmsCheckoutDirectoryRepositoryInterface;
use App\Core\Commerce\Checkout\Infrastructure\Repository\SqlTierCheckoutDirectoryRepository;
use App\Core\Commerce\Checkout\Infrastructure\Repository\SqlTierCheckoutStockAndConsentRepository;
use App\Core\Tier\Application\Service\ActiveTierContext;
use PDO;

/** Resolves or registers customer companies, contacts, and identities for storefront orders. */
final readonly class CmsOrderEntityResolver
{
    private string $tablePrefix;
    private CmsCheckoutDirectoryRepositoryInterface $directoryRepository;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?CmsCheckoutDirectoryRepositoryInterface $directoryRepository = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
        $this->directoryRepository = $directoryRepository
            ?? new SqlTierCheckoutDirectoryRepository($pdo, $this->tablePrefix);
    }

    /** Resolves storefront customer user ID strictly from the authenticated session ID. */
    public function resolveShopUserId(?int $userId): ?int
    {
        return ($userId !== null && $userId > 0) ? $userId : null;
    }

    /** @param array<string, mixed> $customerContext */
    public function resolveOrProvisionCheckoutUser(
        ?int $userId, array $customerContext, ?int $companyId = null, ?int $contactId = null,
    ): ?int {
        if ($userId !== null && $userId > 0) {
            return $userId;
        }
        $cleanData = is_array($customerContext['cleanData'] ?? null) ? $customerContext['cleanData'] : [];
        return (new VirtualTierUserProvisioner($this->pdo))->resolveOrCreateVirtualUser(
            tier: ActiveTierContext::tier($this->tablePrefix),
            email: (string) ($customerContext['email'] ?? ''),
            attributes: [
                'first_name' => (string) ($customerContext['firstName'] ?? ''),
                'last_name' => (string) ($customerContext['lastName'] ?? ''),
                'phone' => isset($customerContext['phone']) ? (string) $customerContext['phone'] : null,
                'company_id' => ($companyId !== null && $companyId < 0) ? 0 : null, 'contact_id' => $contactId,
                'company_name' => isset($cleanData['company_name']) ? (string) $cleanData['company_name'] : null,
                'vat_id' => isset($cleanData['vat_id']) ? (string) $cleanData['vat_id'] : null,
                'account_type' => (string) ($customerContext['orderType'] ?? 'b2c'),
            ],
            isolateExistingActive: true,
        );
    }

    /** @param array<string, mixed> $c */
    public function resolveOrCreateShopCompany(string $name, string $vatId, array $c): int
    {
        return $this->directoryRepository->findOrCreateCompany($name, $vatId, [
            'country_code'    => (string) ($c['company_country'] ?? $c['country'] ?? ''),
            'street'          => (string) ($c['company_street'] ?? $c['street'] ?? ''),
            'building_number' => (string) ($c['company_building_number'] ?? $c['building_number'] ?? ''),
            'postal_code'     => (string) ($c['company_postal_code'] ?? $c['postal_code'] ?? ''),
            'city'            => (string) ($c['company_city'] ?? $c['city'] ?? ''),
            'email'           => (string) ($c['email'] ?? ''),
            'phone'           => (string) ($c['phone'] ?? ''),
        ]);
    }

    /**
     * Resolves B2B company linkage strictly within `<prefix>mod_companies_records` without cross-tier queries
     * or unverified company takeover.
     *
     * @param array<string, mixed> $c
     * @return array{company_id: ?int, contact_company_id: ?int}
     */
    public function resolveCheckoutCompanyContext(
        string $name,
        string $vatId,
        array $c,
        ?int $userId,
        string $email
    ): array {
        $existingId = $this->directoryRepository->findCompanyIdByVatId($vatId);
        if ($existingId !== null) {
            if (!$this->directoryRepository->isVerifiedCompanyMember($userId, $email, $existingId)) {
                return ['company_id' => null, 'contact_company_id' => null];
            }

            return ['company_id' => $existingId, 'contact_company_id' => $existingId];
        }

        $newCmpId = $this->resolveOrCreateShopCompany($name, $vatId, $c);

        return ['company_id' => $newCmpId, 'contact_company_id' => null];
    }

    /** @param array<string, mixed> $c */
    public function resolveOrCreateShopContact(
        string $first,
        string $last,
        string $email,
        ?string $phone,
        ?int $companyId,
        array $c
    ): int {
        return $this->directoryRepository->findOrCreateContact($first, $last, $email, $phone, $companyId, [
            'street'          => (string) ($c['street'] ?? ''),
            'building_number' => (string) ($c['building_number'] ?? ''),
            'postal_code'     => (string) ($c['postal_code'] ?? ''),
            'city'            => (string) ($c['city'] ?? ''),
            'country_code'    => (string) ($c['country'] ?? ''),
        ]);
    }

    public function cartRequiresDigitalConsent(Cart $cart): bool
    {
        return (new SqlTierCheckoutStockAndConsentRepository($this->pdo, $this->tablePrefix))
            ->cartRequiresDigitalConsent($cart);
    }

    /** @param array<string, mixed> $formData */
    public function verifyAvailabilityAndDigitalConsent(Cart $cart, string $orderType, array $formData): void
    {
        (new SqlTierCheckoutStockAndConsentRepository($this->pdo, $this->tablePrefix))
            ->verifyAvailabilityAndDigitalConsent($cart, $orderType, $formData);
    }

    /**
     * @param array<string, mixed> $formData
     * @param array<string, mixed> $cleanData
     */
    public function buildCustomerNote(
        array $formData,
        array $cleanData,
        bool $isLocker,
        ?string $legalNote,
        ?Cart $cart = null
    ): ?string {
        $note = !empty($formData['customer_note'])
            ? CmsInputSanitizer::sanitizeText((string) $formData['customer_note'], 1000) : null;
        if ($isLocker && !empty($cleanData['locker_code'])) {
            $note = trim(($note ?? '') . ' [Parcel Locker: ' . $cleanData['locker_code'] . ']');
        }
        if (!empty($cleanData['buyer_order_reference'])) {
            $note = trim(($note ?? '') . ' [PO: ' . $cleanData['buyer_order_reference'] . ']');
        }
        if ($legalNote !== null) {
            $note = trim(($note ?? '') . ' [' . $legalNote . ']');
        }
        foreach ($cart !== null ? $cart->items : [] as $ci) {
            $cpq = is_array($ci->attributesSnapshot['cpq'] ?? null) ? $ci->attributesSnapshot['cpq'] : [];
            if ($cpq !== []) {
                $pairs = array_map(static fn(string $k, mixed $v): string => $k . '=' . $v, array_keys($cpq), $cpq);
                $cpqTag = ' [CPQ ' . ($ci->sku ?? $ci->itemName) . ': ' . implode(', ', $pairs) . ']';
                $note = trim(($note ?? '') . $cpqTag);
            }
        }

        return $note;
    }

    /**
     * @param array<string, mixed> $c
     * @param array<string, mixed> $cleanData
     * @param array<string, mixed> $formData
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public function buildOrderAddresses(array $c, array $cleanData, array $formData): array
    {
        $fullName = $c['firstName'] . ' ' . $c['lastName'];
        $billing = [
            'company_name'          => $cleanData['company_name'] ?? null,
            'vat_id'                => $cleanData['vat_id'] ?? null,
            'name'                  => $fullName,
            'first_name'            => $c['firstName'],
            'last_name'             => $c['lastName'],
            'email'                 => $c['email'],
            'street'                => $cleanData['company_street'] ?? $cleanData['street'],
            'building_number'       => $cleanData['company_building_number'] ?? $cleanData['building_number'],
            'apartment_number'      => $cleanData['company_apartment_number'] ?? null,
            'postal_code'           => $cleanData['company_postal_code'] ?? $cleanData['postal_code'],
            'city'                  => $cleanData['company_city'] ?? $cleanData['city'],
            'country'               => $cleanData['company_country'] ?? $c['country'],
            'buyer_order_reference' => $cleanData['buyer_order_reference'] ?? null,
            'jst_flag'              => !empty($formData['jst_flag']),
            'gv_flag'               => !empty($formData['gv_flag']),
        ];
        $shipping = [
            'name'            => $fullName,
            'email'           => $c['email'],
            'phone'           => $c['phone'],
            'street'          => $cleanData['street'],
            'building_number' => $cleanData['building_number'],
            'postal_code'     => $cleanData['postal_code'],
            'city'            => $cleanData['city'],
            'country'         => $c['country'],
            'locker_code'     => $cleanData['locker_code'] ?? null,
        ];

        return [$billing, $shipping];
    }
}
