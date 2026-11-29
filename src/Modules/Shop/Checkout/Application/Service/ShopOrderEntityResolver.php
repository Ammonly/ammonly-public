<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\VirtualTierUserProvisioner;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bMembershipRepository;
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use InvalidArgumentException;
use PDO;

/** Resolves or registers customer companies, contacts, and identities for storefront orders. */
final readonly class ShopOrderEntityResolver
{
    public function __construct(private PDO $pdo) {}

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
            tier: AppTier::from('shop'),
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
        $stmt = $this->pdo->prepare('SELECT `id` FROM `s_mod_companies_records` WHERE `vat_id` = :vat LIMIT 1');
        $stmt->execute([':vat' => $vatId]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false && (int) $existingId > 0) {
            if ($crmId !== null && $crmId > 0) {
                $upd = $this->pdo->prepare(
                    'UPDATE `s_mod_companies_records` '
                    . 'SET `crm_company_id` = COALESCE(`crm_company_id`, :crm) WHERE `id` = :id'
                );
                $upd->execute([':crm' => $crmId, ':id' => (int) $existingId]);
            }
            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_companies_records` ('
            . '`crm_company_id`, `company_name`, `vat_id`, `country_code`, `street`, `building_number`, '
            . '`postal_code`, `city`, `email`, `phone`) '
            . 'VALUES (:crm, :name, :vat, :cc, :str, :bld, :post, :city, :email, :phone)'
        );
        $ins->execute([
            ':crm'   => $crmId,
            ':name'  => $name,
            ':vat'   => $vatId,
            ':cc'    => (string) ($c['company_country'] ?? $c['country'] ?? 'PL'),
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
     * Resolves B2B company linkage during checkout without allowing unverified company takeover.
     *
     * @param array<string, mixed> $c
     * @return array{company_id: ?int, crm_company_id: ?int, contact_company_id: ?int}
     */
    public function resolveCheckoutCompanyContext(
        string $name,
        string $vatId,
        array $c,
        ?int $userId,
        string $email,
        ?ShopCrmOrderSyncService $crmSync = null
    ): array {
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_companies_records');
        $crmSelect = isset($compCols['crm_company_id']) ? ', `crm_company_id`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`{$crmSelect} FROM `s_mod_companies_records` WHERE `vat_id` = :vat LIMIT 1"
        );
        $stmt->execute([':vat' => $vatId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing) && !empty($existing['id'])) {
            $existingId = (int) $existing['id'];
            $isMember = (new SqlShopB2bMembershipRepository($this->pdo))
                ->isVerifiedCompanyMember($userId, $email, $existingId);
            if (!$isMember) {
                return ['company_id' => null, 'crm_company_id' => null, 'contact_company_id' => null];
            }
            $crmId = isset($existing['crm_company_id'])
                ? (int) $existing['crm_company_id']
                : $crmSync?->resolveOrCreateCrmCompany($name, $vatId, $c);
            $this->resolveOrCreateShopCompany($name, $vatId, $c, $crmId);

            return ['company_id' => $existingId, 'crm_company_id' => $crmId, 'contact_company_id' => $existingId];
        }

        $crmCmpId = $crmSync?->resolveOrCreateCrmCompany($name, $vatId, $c);
        $newCmpId = $this->resolveOrCreateShopCompany($name, $vatId, $c, $crmCmpId);

        return ['company_id' => $newCmpId, 'crm_company_id' => $crmCmpId, 'contact_company_id' => null];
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
        $stmt = $this->pdo->prepare('SELECT `id` FROM `s_mod_contacts_records` WHERE `email` = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false && (int) $existingId > 0) {
            if ($crmContactId !== null && $crmContactId > 0) {
                $upd = $this->pdo->prepare(
                    'UPDATE `s_mod_contacts_records` SET '
                    . '`crm_contact_id` = COALESCE(`crm_contact_id`, :crm) WHERE `id` = :id'
                );
                $upd->execute([':crm' => $crmContactId, ':id' => (int) $existingId]);
            }
            return (int) $existingId;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_contacts_records` ('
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
            ':cc'    => (string) ($c['country'] ?? 'PL'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function cartRequiresDigitalConsent(Cart $cart): bool
    {
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_products_records');
        $productIds = [];
        foreach ($cart->items as $item) {
            if ($item->itemType === 'service' || !empty($item->attributesSnapshot['cpq'])) {
                return true;
            }
            if ($item->productId !== null && $item->productId > 0) {
                $productIds[$item->productId] = $item->productId;
            }
        }
        if ($productIds === [] || !isset($prodCols['is_digital_or_custom'])) {
            return false;
        }
        $ids = array_values($productIds);
        $inSql = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM `s_mod_products_records` WHERE `id` IN ({$inSql}) AND `is_digital_or_custom` = 1 LIMIT 1"
        );
        $stmt->execute($ids);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $formData */
    public function verifyAvailabilityAndDigitalConsent(Cart $cart, string $orderType, array $formData): void
    {
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_products_records');
        $varCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_product_variants_records');
        $requiresDigital = !empty($formData['digital_consent_required']);

        $orderedItems = $cart->items;
        usort(
            $orderedItems,
            static fn(CartItem $a, CartItem $b): int => ($a->productId ?? 0) <=> ($b->productId ?? 0)
                ?: (($a->variantId ?? 0) <=> ($b->variantId ?? 0))
        );

        foreach ($orderedItems as $item) {
            if ($item->itemType === 'service' || !empty($item->attributesSnapshot['cpq'])) {
                $requiresDigital = true;
            }
            if ($prodCols !== [] && $this->verifyCartItemAndDetectDigital($item, $prodCols, $varCols)) {
                $requiresDigital = true;
            }
        }

        if ($orderType === 'b2c' && $requiresDigital && empty($formData['digital_consent_accepted'])) {
            throw new InvalidArgumentException(
                'Explicit consent for immediate digital/custom performance (Art. 38) is required.'
            );
        }
    }

    /**
     * @param array<string, mixed> $prodCols
     * @param array<string, mixed> $varCols
     */
    private function verifyCartItemAndDetectDigital(CartItem $item, array $prodCols, array $varCols): bool
    {
        if ($item->itemType !== 'product' || $item->productId === null) {
            return false;
        }
        $qty = max(1, $item->quantity);
        if ($item->variantId !== null && $varCols !== []) {
            $this->verifyAndReserveVariantStock($item, $varCols, $qty);
        }
        $cols = ['`id`'];
        if (isset($prodCols['is_digital_or_custom'])) {
            $cols[] = '`is_digital_or_custom`';
        }
        if (isset($prodCols['stock_quantity'])) {
            $cols[] = '`stock_quantity`';
        }
        $selectCols = implode(', ', $cols);
        $predParts = ['1 = 1'];
        if (isset($prodCols['is_for_sale'])) {
            $predParts[] = '`is_for_sale` = 1';
        }
        if (isset($prodCols['special_access'])) {
            $predParts[] = '`special_access` = 1';
        }
        $pred = implode(' AND ', $predParts);
        $pStmt = $this->pdo->prepare(
            "SELECT {$selectCols} FROM `s_mod_products_records` WHERE `id` = :id AND {$pred} LIMIT 1"
        );
        $pStmt->execute([':id' => $item->productId]);
        $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($pRow)) {
            throw new ShopCheckoutException('Product is currently unavailable: ' . $item->itemName);
        }
        $hasProdStock = array_key_exists('stock_quantity', $pRow) && $pRow['stock_quantity'] !== null;
        if ($item->variantId === null && $hasProdStock) {
            $this->decrementProductStockAtomically($item->productId, $qty, $item->itemName);
        }

        return !empty($pRow['is_digital_or_custom']);
    }

    /** @param array<string, mixed> $varCols */
    private function verifyAndReserveVariantStock(CartItem $item, array $varCols, int $qty): void
    {
        $hasStock = isset($varCols['stock_quantity']);
        $sel = $hasStock ? '`id`, `stock_quantity`' : '`id`';
        $activePred = isset($varCols['is_active']) ? ' AND `is_active` = 1' : '';
        $vStmt = $this->pdo->prepare(
            "SELECT {$sel} FROM `s_mod_product_variants_records` "
            . "WHERE `id` = :vid AND `product_id` = :pid{$activePred} LIMIT 1"
        );
        $vStmt->execute([':vid' => $item->variantId, ':pid' => $item->productId]);
        $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($vRow)) {
            throw new ShopCheckoutException('Selected product variant is unavailable: ' . $item->itemName);
        }
        if ($hasStock && $vRow['stock_quantity'] !== null) {
            $upd = $this->pdo->prepare(
                'UPDATE `s_mod_product_variants_records` SET `stock_quantity` = `stock_quantity` - :qty '
                . "WHERE `id` = :vid AND `product_id` = :pid{$activePred} AND `stock_quantity` >= :min_qty"
            );
            $upd->execute([':qty' => $qty, ':vid' => $item->variantId, ':pid' => $item->productId, ':min_qty' => $qty]);
            if ($upd->rowCount() !== 1) {
                throw new ShopCheckoutException('Insufficient variant stock available: ' . $item->itemName);
            }
        }
    }

    private function decrementProductStockAtomically(int $productId, int $qty, string $itemName): void
    {
        $upd = $this->pdo->prepare(
            'UPDATE `s_mod_products_records` SET `stock_quantity` = `stock_quantity` - :qty '
            . 'WHERE `id` = :id AND `stock_quantity` >= :min_qty'
        );
        $upd->execute([':qty' => $qty, ':id' => $productId, ':min_qty' => $qty]);
        if ($upd->rowCount() !== 1) {
            throw new ShopCheckoutException('Insufficient stock available for product: ' . $itemName);
        }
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
        if ($isLocker && !empty($cleanData['paczkomat_code'])) {
            $note = trim(($note ?? '') . ' [Paczkomat: ' . $cleanData['paczkomat_code'] . ']');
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
            'paczkomat_code'  => $cleanData['paczkomat_code'] ?? null,
        ];

        return [$billing, $shipping];
    }
}
