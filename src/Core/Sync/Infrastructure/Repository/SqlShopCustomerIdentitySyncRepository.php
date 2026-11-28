<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CrmIdentityResolverService;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use PDO;

/**
 * Outbound `Shop -> CRM` customer identity (`s_mod_users_records` -> `#45/#47`) and catalog ID
 * mapping repository via `PanelShopTierConnectionPool`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopCustomerIdentitySyncRepository
{
    public function __construct(
        private SqlShopErpMirrorSyncRepository $repo
    ) {
    }

    public function syncShopCustomerToCrm(int $shopUserId): ?int
    {
        if (
            $shopUserId <= 0
            || !$this->repo->tableExists('s_mod_users_records')
            || !$this->repo->tableExists('c_mod_contacts_records')
        ) {
            return null;
        }
        $pool = $this->repo->getPool();
        $shopPdo = $pool->shop();
        $stmt = $shopPdo->prepare(
            'SELECT `id`, `email`, `first_name`, `last_name`, `phone`, `company_name`, `vat_id`, '
            . '`company_id`, `account_type`, `special_access` '
            . 'FROM `s_mod_users_records` WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $shopUserId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user) || trim((string) ($user['email'] ?? '')) === '') {
            return null;
        }
        $addr = $this->fetchDefaultShopAddress($shopPdo, $shopUserId);

        return SyncExecutionContext::runSuppressed(
            fn(): ?int => $this->syncLoadedShopUserToCrm($pool, $shopPdo, $user, $addr)
        );
    }

    /**
     * @param array<string, mixed>      $user
     * @param array<string, mixed>|null $addr
     */
    private function syncLoadedShopUserToCrm(
        PanelShopTierConnectionPool $pool,
        PDO $shopPdo,
        array $user,
        ?array $addr,
    ): ?int {
        $resolver = new CrmIdentityResolverService(
            $pool->crm(),
            null,
            new SqlSyncIdentityMapRepository($pool->panel())
        );
        [$shopCompanyId, $crmCompanyId] = $this->syncCustomerCompany($shopPdo, $resolver, $user, $addr);
        if ($shopCompanyId !== null && (int) ($user['company_id'] ?? 0) !== $shopCompanyId) {
            $shopPdo->prepare('UPDATE `s_mod_users_records` SET `company_id` = :cid WHERE `id` = :uid')
                ->execute([':cid' => $shopCompanyId, ':uid' => (int) $user['id']]);
        }

        $email = strtolower(trim((string) $user['email']));
        $rawFirst = ($user['first_name'] ?? '') !== '' ? $user['first_name'] : ($addr['first_name'] ?? 'Customer');
        $rawLast = ($user['last_name'] ?? '') !== '' ? $user['last_name'] : ($addr['last_name'] ?? 'Shop');
        $first = trim((string) $rawFirst);
        $last = trim((string) $rawLast);
        $rawPhone = trim((string) (($user['phone'] ?? '') !== '' ? $user['phone'] : ($addr['phone'] ?? '')));
        $phone = $rawPhone !== '' ? $rawPhone : null;
        $shopContactId = $this->upsertShopContactForUser(
            $shopPdo, $email, $first, $last, $phone, $shopCompanyId, $addr
        );
        $crmContactId = $resolver->resolveOrCreateContact(
            $first,
            $last,
            $email,
            $phone,
            $crmCompanyId,
            [
                'company_name'    => $user['company_name'] ?? ($addr['company_name'] ?? ''),
                'street'          => $addr['street'] ?? '',
                'building_number' => $addr['building_number'] ?? '',
                'postal_code'     => $addr['postal_code'] ?? '',
                'city'            => $addr['city'] ?? '',
                'country'         => $addr['country_code'] ?? 'PL',
            ],
            $shopContactId
        );
        if ($crmContactId !== null && $shopContactId !== null) {
            $shopPdo->prepare('UPDATE `s_mod_contacts_records` SET `crm_contact_id` = :c WHERE `id` = :id')
                ->execute([':c' => $crmContactId, ':id' => $shopContactId]);
        }

        return $crmContactId ?? $crmCompanyId;
    }

    public function resolveCrmContactIdForShopUser(int $shopUserId): ?int
    {
        if ($shopUserId <= 0 || !$this->repo->tableExists('c_mod_contacts_records')) {
            return null;
        }

        return $this->syncShopCustomerToCrm($shopUserId);
    }

    /** @return array{products: array<int, int>, services: array<int, int>} */
    public function preloadCrmCatalogIdsByShopId(): array
    {
        $products = [];
        $services = [];
        $shopPdo = $this->repo->getPool()->shop();
        if ($this->repo->tableExists('s_mod_products_records')) {
            $stmt = $shopPdo->query(
                'SELECT `id`, `crm_product_id` FROM `s_mod_products_records` WHERE `crm_product_id` IS NOT NULL'
            );
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $products[(int) $r['id']] = (int) $r['crm_product_id'];
            }
        }
        if ($this->repo->tableExists('s_mod_services_records')) {
            $stmt = $shopPdo->query(
                'SELECT `id`, `crm_service_id` FROM `s_mod_services_records` WHERE `crm_service_id` IS NOT NULL'
            );
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $services[(int) $r['id']] = (int) $r['crm_service_id'];
            }
        }

        return ['products' => $products, 'services' => $services];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $addr
     * @return array{0: ?int, 1: ?int}
     */
    private function syncCustomerCompany(
        PDO $shopPdo, CrmIdentityResolverService $resolver, array $user, array $addr
    ): array {
        $shopCompId = !empty($user['company_id']) ? (int) $user['company_id'] : null;
        $compName = trim((string) ($user['company_name'] ?: ($addr['company_name'] ?? '')));
        $vatId = trim((string) ($user['vat_id'] ?: ($addr['vat_id'] ?? '')));
        if ($shopCompId === null && $compName === '' && $vatId === '') {
            return [null, null];
        }
        [$shopCompId, $compName, $vatId] = $this->ensureShopCompanyRow(
            $shopPdo, $shopCompId, $compName, $vatId, $user, $addr
        );
        $crmCompId = $compName !== ''
            ? $resolver->resolveOrCreateCompany($compName, $vatId, [
                'company_street'          => $addr['street'] ?? '',
                'company_building_number' => $addr['building_number'] ?? '',
                'company_postal_code'     => $addr['postal_code'] ?? '',
                'company_city'            => $addr['city'] ?? '',
                'company_country'         => $addr['country_code'] ?? 'PL',
                'email'                   => $user['email'],
                'phone'                   => $user['phone'] ?? '',
            ], $shopCompId)
            : null;
        if ($crmCompId !== null && $shopCompId !== null && $this->repo->tableExists('s_mod_companies_records')) {
            $shopPdo->prepare('UPDATE `s_mod_companies_records` SET `crm_company_id` = :c WHERE `id` = :id')
                ->execute([':c' => $crmCompId, ':id' => $shopCompId]);
        }

        return [$shopCompId, $crmCompId];
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $addr
     * @return array{0: ?int, 1: string, 2: string}
     */
    private function ensureShopCompanyRow(
        PDO $shopPdo, ?int $shopCompId, string $compName, string $vatId, array $user, array $addr
    ): array {
        if (!$this->repo->tableExists('s_mod_companies_records')) {
            return [$shopCompId, $compName, $vatId];
        }
        if ($shopCompId !== null) {
            $stmt = $shopPdo->prepare(
                'SELECT `company_name`, `vat_id` FROM `s_mod_companies_records` WHERE `id` = :id'
            );
            $stmt->execute([':id' => $shopCompId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $compName = $compName !== '' ? $compName : trim((string) ($row['company_name'] ?? ''));
                $vatId = $vatId !== '' ? $vatId : trim((string) ($row['vat_id'] ?? ''));
            }
            return [$shopCompId, $compName, $vatId];
        }
        $shopPdo->prepare(
            'INSERT INTO `s_mod_companies_records` (`company_name`, `vat_id`, `country_code`, `email`, `phone`) '
            . 'VALUES (:nm, :vat, :cc, :em, :ph)'
        )->execute([
            ':nm' => $compName !== '' ? $compName : $vatId, ':vat' => $vatId,
            ':cc' => (string) ($addr['country_code'] ?? 'PL'), ':em' => (string) $user['email'],
            ':ph' => $user['phone'] ?? null,
        ]);

        return [(int) $shopPdo->lastInsertId(), $compName, $vatId];
    }

    /** @param array<string, mixed> $addr */
    private function upsertShopContactForUser(
        PDO $shopPdo, string $email, string $first, string $last, ?string $phone, ?int $shopCompId, array $addr
    ): ?int {
        if (!$this->repo->tableExists('s_mod_contacts_records')) {
            return null;
        }
        $chk = $shopPdo->prepare('SELECT `id` FROM `s_mod_contacts_records` WHERE LOWER(`email`) = :em LIMIT 1');
        $chk->execute([':em' => $email]);
        $existingId = (int) ($chk->fetchColumn() ?: 0);
        if ($existingId > 0) {
            $shopPdo->prepare(
                'UPDATE `s_mod_contacts_records` SET `first_name` = :fn, `last_name` = :ln, '
                . '`phone` = COALESCE(:ph, `phone`), `company_id` = COALESCE(:cmp, `company_id`) WHERE `id` = :id'
            )->execute([
                ':fn' => $first, ':ln' => $last, ':ph' => $phone, ':cmp' => $shopCompId, ':id' => $existingId,
            ]);

            return $existingId;
        }
        $shopPdo->prepare(
            'INSERT INTO `s_mod_contacts_records` (`company_id`, `first_name`, `last_name`, `email`, `phone`, '
            . '`street`, `building_number`, `postal_code`, `city`, `country_code`) '
            . 'VALUES (:cmp, :fn, :ln, :em, :ph, :str, :bld, :pst, :cty, :cc)'
        )->execute([
            ':cmp' => $shopCompId, ':fn' => $first, ':ln' => $last, ':em' => $email, ':ph' => $phone,
            ':str' => $addr['street'] ?? null, ':bld' => $addr['building_number'] ?? null,
            ':pst' => $addr['postal_code'] ?? null, ':cty' => $addr['city'] ?? null,
            ':cc'  => (string) ($addr['country_code'] ?? 'PL'),
        ]);

        return (int) $shopPdo->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function fetchDefaultShopAddress(PDO $shopPdo, int $shopUserId): array
    {
        if (!$this->repo->tableExists('s_mod_customer_addresses_records')) {
            return [];
        }
        $stmt = $shopPdo->prepare(
            'SELECT `first_name`, `last_name`, `phone`, `company_name`, `vat_id`, `street`, '
            . '`building_number`, `postal_code`, `city`, `country_code` '
            . 'FROM `s_mod_customer_addresses_records` WHERE `user_id` = :uid AND `special_access` = 1 '
            . 'ORDER BY `is_default` DESC, `id` ASC LIMIT 1'
        );
        $stmt->execute([':uid' => $shopUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }
}
