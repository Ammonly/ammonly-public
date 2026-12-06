<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\VirtualTierUserProvisioner;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bMembershipRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutStockAndConsentRepository;
use PDO;

/** Resolves or registers customer companies, contacts, and identities for storefront orders. */
final readonly class ShopOrderEntityResolver
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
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
            tier: AppTier::tryFromPrefix($this->tablePrefix) ?? AppTier::shop(),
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
    public function resolveOrCreateShopCompany(string $name, string $vatId, array $c, ?int $crmId): int
    {
        $companiesTable = $this->companiesTable();
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$companiesTable}` WHERE `vat_id` = :vat LIMIT 1");
        $stmt->execute([':vat' => $vatId]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false && (int) $existingId > 0) {
            if ($crmId !== null && $crmId > 0) {
                $upd = $this->pdo->prepare(
                    "UPDATE `{$companiesTable}` "
                    . 'SET `crm_company_id` = COALESCE(`crm_company_id`, :crm) WHERE `id` = :id'
                );
                $upd->execute([':crm' => $crmId, ':id' => (int) $existingId]);
            }
            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO `{$companiesTable}` ("
            . '`crm_company_id`, `company_name`, `vat_id`, `country_code`, `street`, `building_number`, '
            . '`postal_code`, `city`, `email`, `phone`) '
            . 'VALUES (:crm, :name, :vat, :cc, :str, :bld, :post, :city, :email, :phone)'
        );
        $ins->execute([
            ':crm'   => $crmId,
            ':name'  => $name,
            ':vat'   => $vatId,
            ':cc'    => (string) ($c['company_country'] ?? $c['country'] ?? ''),
            ':str'   => (string) ($c['company_street'] ?? $c['street'] ?? ''),
            ':bld'   => (string) ($c['company_building_number'] ?? $c['building_number'] ?? ''),
            ':post'  => (string) ($c['company_postal_code'] ?? $c['postal_code'] ?? ''),
            ':city'  => (string) ($c['company_city'] ?? $c['city'] ?? ''),
            ':email' => (string) ($c['email'] ?? ''),
            ':phone' => (string) ($c['phone'] ?? ''),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Resolves B2B company linkage strictly within `<prefix>mod_companies_records` without cross-tier `c_*` queries
     * or unverified company takeover.
     *
     * @param array<string, mixed> $c
     * @return array{company_id: ?int, crm_company_id: ?int, contact_company_id: ?int}
     */
    public function resolveCheckoutCompanyContext(
        string $name,
        string $vatId,
        array $c,
        ?int $userId,
        string $email
    ): array {
        $companiesTable = $this->companiesTable();
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $companiesTable);
        $crmSelect = isset($compCols['crm_company_id']) ? ', `crm_company_id`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`{$crmSelect} FROM `{$companiesTable}` WHERE `vat_id` = :vat LIMIT 1"
        );
        $stmt->execute([':vat' => $vatId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing) && !empty($existing['id'])) {
            $existingId = (int) $existing['id'];
            $isMember = (new SqlShopB2bMembershipRepository($this->pdo, $this->tablePrefix))
                ->isVerifiedCompanyMember($userId, $email, $existingId);
            if (!$isMember) {
                return ['company_id' => null, 'crm_company_id' => null, 'contact_company_id' => null];
            }
            $crmId = isset($existing['crm_company_id']) && (int) $existing['crm_company_id'] > 0
                ? (int) $existing['crm_company_id']
                : null;
            $this->resolveOrCreateShopCompany($name, $vatId, $c, $crmId);

            return ['company_id' => $existingId, 'crm_company_id' => $crmId, 'contact_company_id' => $existingId];
        }

        $newCmpId = $this->resolveOrCreateShopCompany($name, $vatId, $c, null);

        return ['company_id' => $newCmpId, 'crm_company_id' => null, 'contact_company_id' => null];
    }

    /** @param array<string, mixed> $c */
    public function resolveOrCreateShopContact(
        string $first,
        string $last,
        string $email,
        ?string $phone,
        ?int $companyId,
        ?int $crmContactId,
        array $c
    ): int {
        $contactsTable = $this->tablePrefix . 'mod_contacts_records';
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$contactsTable}` WHERE `email` = :email LIMIT 1");
        $stmt->execute([':email' => $email]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false && (int) $existingId > 0) {
            if ($crmContactId !== null && $crmContactId > 0) {
                $upd = $this->pdo->prepare(
                    "UPDATE `{$contactsTable}` SET "
                    . '`crm_contact_id` = COALESCE(`crm_contact_id`, :crm) WHERE `id` = :id'
                );
                $upd->execute([':crm' => $crmContactId, ':id' => (int) $existingId]);
            }
            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            "INSERT INTO `{$contactsTable}` ("
            . '`crm_contact_id`, `company_id`, `first_name`, `last_name`, `email`, `phone`, '
            . '`street`, `building_number`, `postal_code`, `city`, `country_code`) '
            . 'VALUES (:crm, :cmp, :fn, :ln, :email, :phone, :str, :bld, :post, :city, :cc)'
        );
        $ins->execute([
            ':crm'   => $crmContactId,
            ':cmp'   => $companyId,
            ':fn'    => $first,
            ':ln'    => $last,
            ':email' => $email,
            ':phone' => $phone,
            ':str'   => (string) ($c['street'] ?? ''),
            ':bld'   => (string) ($c['building_number'] ?? ''),
            ':post'  => (string) ($c['postal_code'] ?? ''),
            ':city'  => (string) ($c['city'] ?? ''),
            ':cc'    => (string) ($c['country'] ?? ''),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function cartRequiresDigitalConsent(Cart $cart): bool
    {
        return (new SqlShopCheckoutStockAndConsentRepository($this->pdo, $this->tablePrefix))
            ->cartRequiresDigitalConsent($cart);
    }

    /** @param array<string, mixed> $formData */
    public function verifyAvailabilityAndDigitalConsent(Cart $cart, string $orderType, array $formData): void
    {
        (new SqlShopCheckoutStockAndConsentRepository($this->pdo, $this->tablePrefix))
            ->verifyAvailabilityAndDigitalConsent($cart, $orderType, $formData);
    }

    private function companiesTable(): string
    {
        return $this->tablePrefix . 'mod_companies_records';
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
            ? ShopInputSanitizer::sanitizeText((string) $formData['customer_note'], 1000) : null;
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
