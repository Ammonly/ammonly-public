<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/** Inbound `CRM -> Shop` read-model projector for `#45 Companies`, `#47 Contacts`, and `#70 Sales Invoices`. */
final readonly class SqlShopCompanyAndInvoiceProjector
{
    private const string ORDER_RECENT_SQL = 'ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim';

    private SqlShopInvoiceMirrorProjector $invoiceProjector;

    public function __construct(
        private SqlShopErpMirrorSyncRepository $repo,
        ?SqlShopInvoiceMirrorProjector $invoiceProjector = null
    ) {
        $this->invoiceProjector = $invoiceProjector ?? new SqlShopInvoiceMirrorProjector($repo);
    }

    public function projectCrmCompaniesAndContactsToShop(int $limit = 100): int
    {
        return SyncExecutionContext::runSuppressed(
            fn(): int => $this->syncCrmCompaniesToShop($limit) + $this->syncCrmContactsToShop($limit)
        );
    }

    public function projectCrmInvoicesToShop(int $limit = 100): int
    {
        return $this->invoiceProjector->projectCrmInvoicesToShop($limit);
    }

    private function syncCrmCompaniesToShop(int $limit): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $hasTables = $this->repo->tableExists(AppTier::crm()->moduleTable('companies'))
            && $this->repo->tableExists(AppTier::shop()->moduleTable('companies'));
        if (!$hasTables) {
            return 0;
        }
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $shopPdo = $pool->shop();
        [$existingByCrmId, $existingByVat] = $this->preloadExistingShopCompanies($shopPdo);
        $linkedIds = array_keys($existingByCrmId);
        $crmCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('companies'));
        $optCredit = isset($crmCols['credit_limit_gross']) ? ', `credit_limit_gross`' : '';
        $optTerms = isset($crmCols['payment_term_days']) ? ', `payment_term_days`' : '';
        $inClause = $linkedIds !== []
            ? ' OR `id` IN (' . implode(',', array_map('intval', array_slice($linkedIds, 0, 500))) . ')'
            : '';
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `name`, `tax_identifier`, `status`, `email`, `phone`, `address_street`, '
            . '`address_building_number`, `address_apartment_number`, `address_postal_code`, '
            . "`address_city`, `address_country`, `special_access`, `is_shared`{$optCredit}{$optTerms} "
            . "FROM `{$crmPrefix}mod_companies_records` WHERE (`is_shared` = 1{$inClause}) " . self::ORDER_RECENT_SQL
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $crmId = (int) $r['id'];
            $vat = trim((string) ($r['tax_identifier'] ?? ''));
            $existingId = $existingByCrmId[$crmId] ?? ($vat !== '' ? ($existingByVat[$vat] ?? 0) : 0);
            $savedId = $this->upsertShopCompanyMirror($shopPdo, $r, $existingId);
            $existingByCrmId[$crmId] = $savedId;
            if ($vat !== '') {
                $existingByVat[$vat] = $savedId;
            }
            $count++;
        }

        return $count;
    }

    /**
     * A company the CRM staff shared with the storefront is curated data (`is_verified = 1`); a row that is merely
     * linked to a self-declared checkout company keeps its unverified state.
     *
     * @param array<string, mixed> $r
     */
    private function upsertShopCompanyMirror(PDO $shopPdo, array $r, int $existingId): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        $crmId = (int) $r['id'];
        $vat = trim((string) ($r['tax_identifier'] ?? ''));
        $cc = strtoupper(trim((string) ($r['address_country'] ?? '')));
        $sa = ((int) ($r['special_access'] ?? 1) === 1 && (string) ($r['status'] ?? 'active') !== 'inactive') ? 1 : 0;
        $params = [
            ':cid' => $crmId, ':nm' => (string) $r['name'], ':vat' => $vat,
            ':cc' => strlen($cc) === 2 ? $cc : '', ':str' => $r['address_street'] ?? null,
            ':bld' => $r['address_building_number'] ?? null, ':apt' => $r['address_apartment_number'] ?? null,
            ':pst' => $r['address_postal_code'] ?? null, ':cty' => $r['address_city'] ?? null,
            ':em' => $r['email'] ?? null, ':ph' => $r['phone'] ?? null,
            ':cred' => isset($r['credit_limit_gross']) ? (float) $r['credit_limit_gross'] : null,
            ':trm' => isset($r['payment_term_days']) ? (int) $r['payment_term_days'] : null, ':sa' => $sa,
            ':ver' => (int) ($r['is_shared'] ?? 0) === 1 ? 1 : 0,
        ];
        if ($existingId > 0) {
            $shopPdo->prepare(
                "UPDATE `{$shopPrefix}mod_companies_records` SET `crm_company_id` = :cid, `company_name` = :nm, "
                . "`vat_id` = CASE WHEN :vat <> '' THEN :vat2 ELSE `vat_id` END, `country_code` = :cc, "
                . '`street` = COALESCE(:str, `street`), `building_number` = COALESCE(:bld, `building_number`), '
                . '`apartment_number` = COALESCE(:apt, `apartment_number`), '
                . '`postal_code` = COALESCE(:pst, `postal_code`), `city` = COALESCE(:cty, `city`), '
                . '`email` = COALESCE(:em, `email`), `phone` = COALESCE(:ph, `phone`), '
                . '`credit_limit_gross` = COALESCE(:cred, `credit_limit_gross`), '
                . '`payment_term_days` = COALESCE(:trm, `payment_term_days`), `special_access` = :sa, '
                . '`is_verified` = CASE WHEN :ver = 1 THEN 1 ELSE `is_verified` END WHERE `id` = :id'
            )->execute($params + [':vat2' => $vat, ':id' => $existingId]);
            return $existingId;
        }
        $params[':cred'] ??= 0.0;
        $params[':trm'] ??= 0;
        $shopPdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_companies_records` (`crm_company_id`, `company_name`, `vat_id`, "
                . "`country_code`, "
            . '`street`, `building_number`, `apartment_number`, `postal_code`, `city`, `email`, `phone`, '
            . '`credit_limit_gross`, `payment_term_days`, `special_access`, `is_verified`) '
            . 'VALUES (:cid, :nm, :vat, :cc, :str, :bld, :apt, :pst, :cty, :em, :ph, :cred, :trm, :sa, :ver)'
        )->execute($params);

        return (int) $shopPdo->lastInsertId();
    }

    private function syncCrmContactsToShop(int $limit): int
    {
        $shopCompaniesTable = AppTier::shop()->moduleTable('companies');
        if (
            !$this->repo->tableExists(AppTier::crm()->moduleTable('contacts'))
            || !$this->repo->tableExists(AppTier::shop()->moduleTable('contacts'))
        ) {
            return 0;
        }
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $shopPdo = $pool->shop();
        $cCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('contacts'));
        if (!isset($cCols['is_shared'])) {
            return 0;
        }

        [$existingByCrmId, $existingByEmail] = $this->preloadExistingShopContacts($shopPdo);
        $rows = $this->fetchCandidateCrmContacts($crmPdo, $limit, array_keys($existingByCrmId));
        $compMap = $rows !== [] ? $this->preloadShopIdMap($shopPdo, $shopCompaniesTable, 'crm_company_id') : [];
        $crmCompanyByContact = $this->preloadPrimaryCrmCompanyByContact($crmPdo, array_column($rows, 'id'));
        $emails = array_values(array_unique(array_map(
            static fn(array $r): string => strtolower(trim((string) $r['email'])),
            $rows
        )));
        $matchingUsers = $this->preloadMatchingShopUserEmails($shopPdo, $emails);

        $count = 0;
        foreach ($rows as $r) {
            $crmId = (int) $r['id'];
            $email = strtolower(trim((string) $r['email']));
            $existingId = $existingByCrmId[$crmId] ?? ($existingByEmail[$email] ?? 0);
            $crmCompId = $crmCompanyByContact[$crmId] ?? null;
            $shopCompId = $crmCompId !== null ? ($compMap[$crmCompId] ?? null) : null;
            $savedId = $this->upsertShopContactMirror(
                $shopPdo,
                $r,
                $existingId,
                $shopCompId,
                isset($matchingUsers[$email])
            );
            if ($savedId !== null) {
                $existingByCrmId[$crmId] = $savedId;
                $existingByEmail[$email] = $savedId;
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param list<int> $existingCrmContactIds
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateCrmContacts(PDO $crmPdo, int $limit, array $existingCrmContactIds): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $shareClause = '(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)';
        if ($existingCrmContactIds !== []) {
            $idsSql = implode(',', array_map('intval', array_slice($existingCrmContactIds, 0, 500)));
            $shareClause = "({$shareClause} OR `id` IN ({$idsSql}))";
        }
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `first_name`, `last_name`, `email`, `phone`, `address_street`, '
            . '`address_building_number`, `address_apartment_number`, `address_postal_code`, '
            . '`address_city`, `address_country`, `is_shared`, `special_access` '
            . "FROM `{$crmPrefix}mod_contacts_records` WHERE `email` IS NOT NULL AND TRIM(`email`) <> '' "
            . "AND {$shareClause} " . self::ORDER_RECENT_SQL
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $r */
    private function upsertShopContactMirror(
        PDO $shopPdo,
        array $r,
        int $existingId,
        ?int $shopCompId,
        bool $hasShopUser
    ): ?int {
        $shopPrefix = AppTier::shop()->prefix();
        $shopUsersTable = AppTier::shop()->moduleTable('users');
        $crmId = (int) $r['id'];
        $email = strtolower(trim((string) $r['email']));
        $crmAccess = (int) ($r['special_access'] ?? 1);
        $isShared = (int) ($r['is_shared'] ?? 0) === 1;
        $isActiveShared = $isShared && $crmAccess === 1;

        if ($existingId <= 0 && (!$isActiveShared || ($shopCompId === null && !$hasShopUser))) {
            return null;
        }

        $targetAccess = $this->resolveTargetAccess($isActiveShared, $crmAccess);
        $cc = strtoupper(trim((string) ($r['address_country'] ?? '')));
        $params = [
            ':cid' => $crmId, ':scmp' => $shopCompId, ':b2b' => ($shopCompId !== null && $isActiveShared) ? 1 : 0,
            ':fn' => (string) $r['first_name'], ':ln' => (string) $r['last_name'], ':em' => $email,
            ':ph' => $r['phone'] ?? null, ':str' => $r['address_street'] ?? null,
            ':bld' => $r['address_building_number'] ?? null, ':apt' => $r['address_apartment_number'] ?? null,
            ':pst' => $r['address_postal_code'] ?? null, ':cty' => $r['address_city'] ?? null,
            ':cc' => strlen($cc) === 2 ? $cc : '', ':sa' => $targetAccess,
        ];
        if ($existingId > 0) {
            $shopPdo->prepare(
                "UPDATE `{$shopPrefix}mod_contacts_records` SET `crm_contact_id` = :cid, "
                . '`company_id` = COALESCE(:scmp, `company_id`), '
                . "`is_b2b_verified` = CASE WHEN :b2b <> '0' THEN 1 ELSE `is_b2b_verified` END, "
                . '`first_name` = :fn, `last_name` = :ln, `email` = :em, `phone` = COALESCE(:ph, `phone`), '
                . '`street` = COALESCE(:str, `street`), `building_number` = COALESCE(:bld, `building_number`), '
                . '`apartment_number` = COALESCE(:apt, `apartment_number`), '
                . '`postal_code` = COALESCE(:pst, `postal_code`), `city` = COALESCE(:cty, `city`), '
                . '`country_code` = :cc, `special_access` = :sa WHERE `id` = :id'
            )->execute($params + [':id' => $existingId]);
            $savedId = $existingId;
        } else {
            $shopPdo->prepare(
                "INSERT INTO `{$shopPrefix}mod_contacts_records` (`crm_contact_id`, `company_id`, `is_b2b_verified`, "
                . '`first_name`, `last_name`, `email`, `phone`, `street`, `building_number`, `apartment_number`, '
                . '`postal_code`, `city`, `country_code`, `special_access`) '
                . 'VALUES (:cid, :scmp, :b2b, :fn, :ln, :em, :ph, :str, :bld, :apt, :pst, :cty, :cc, :sa)'
            )->execute($params);
            $savedId = (int) $shopPdo->lastInsertId();
        }

        if ($shopCompId !== null && $crmAccess === 1 && $isShared && $this->repo->tableExists($shopUsersTable)) {
            $verGuard = \App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerEmailVerificationRepository
                ::buildVerifiedUserSqlPredicate($shopPdo, "`{$shopUsersTable}`");
            $uCols = SqlTableSchemaHelper::getTableColumns($shopPdo, $shopUsersTable);
            $b2bVerSet = isset($uCols['b2b_membership_verified']) ? ', `b2b_membership_verified` = 1' : '';
            $shopPdo->prepare(
                "UPDATE `{$shopUsersTable}` SET `company_id` = :scmp, "
                . "`account_type` = 'b2b'{$b2bVerSet} WHERE LOWER(`email`) = :em AND `special_access` = 1" . $verGuard
            )->execute([':scmp' => $shopCompId, ':em' => $email]);
        }

        return $savedId;
    }

    private function resolveTargetAccess(bool $isActiveShared, int $crmAccess): int
    {
        if ($isActiveShared) {
            return 1;
        }

        return $crmAccess !== 1 ? $crmAccess : 0;
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingShopCompanies(PDO $shopPdo): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        [$byCrmId, $byVat] = [[], []];
        $cols = SqlTableSchemaHelper::getTableColumns($shopPdo, "{$shopPrefix}mod_companies_records");
        $verCol = isset($cols['is_verified']) ? ', `is_verified`' : '';
        $stmt = $shopPdo->query(
            "SELECT `id`, `crm_company_id`, `vat_id`{$verCol} FROM `{$shopPrefix}mod_companies_records`"
        );
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $sid = (int) $r['id'];
            if (!empty($r['crm_company_id'])) {
                $byCrmId[(int) $r['crm_company_id']] = $sid;
            }
            $vat = trim((string) ($r['vat_id'] ?? ''));
            $canReuseByVat = !isset($cols['is_verified']) || !empty($r['is_verified']) || !empty($r['crm_company_id']);
            if ($vat !== '' && $canReuseByVat) {
                $byVat[$vat] = $sid;
            }
        }

        return [$byCrmId, $byVat];
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingShopContacts(PDO $shopPdo): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $byCrmId = [];
        $byEmail = [];
        $stmt = $shopPdo->query("SELECT `id`, `crm_contact_id`, `email` FROM `{$shopPrefix}mod_contacts_records`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $sid = (int) $r['id'];
            if (!empty($r['crm_contact_id'])) {
                $byCrmId[(int) $r['crm_contact_id']] = $sid;
            }
            $em = strtolower(trim((string) ($r['email'] ?? '')));
            if ($em !== '') {
                $byEmail[$em] = $sid;
            }
        }

        return [$byCrmId, $byEmail];
    }

    /**
     * @param list<string> $emails
     * @return array<string, true>
     */
    private function preloadMatchingShopUserEmails(PDO $shopPdo, array $emails): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($emails === [] || !$this->repo->tableExists(AppTier::shop()->moduleTable('users'))) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($emails), '?'));
        $stmt = $shopPdo->prepare("SELECT `email` FROM `{$shopPrefix}mod_users_records` "
            . "WHERE LOWER(`email`) IN ({$ph})");
        $stmt->execute($emails);
        $set = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $em = strtolower(trim((string) $raw));
            if ($em !== '') {
                $set[$em] = true;
            }
        }

        return $set;
    }

    /** @return array<int, int> */
    private function preloadShopIdMap(PDO $shopPdo, string $table, string $crmCol): array
    {
        if (!$this->repo->tableExists($table)) {
            return [];
        }
        $map = [];
        $stmt = $shopPdo->query("SELECT `id`, `{$crmCol}` FROM `{$table}` WHERE `{$crmCol}` IS NOT NULL");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r[$crmCol]] = (int) $r['id'];
        }

        return $map;
    }

    /**
     * @param list<mixed> $contactIds
     * @return array<int, int>
     */
    private function preloadPrimaryCrmCompanyByContact(PDO $crmPdo, array $contactIds): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmRelationCompaniesContactsRecordsTable = AppTier::crm()->relationTable('companies_contacts_records');
        if ($contactIds === [] || !$this->repo->tableExists($crmRelationCompaniesContactsRecordsTable)) {
            return [];
        }
        $inSql = implode(',', array_map('intval', $contactIds));
        $stmt = $crmPdo->query(
            'SELECT rel.`contact_id`, MIN(rel.`company_id`) AS `company_id` '
            . "FROM `{$crmPrefix}rel_companies_contacts_records` rel "
            . "INNER JOIN `{$crmPrefix}mod_companies_records` cmp ON cmp.`id` = rel.`company_id` "
            . "WHERE rel.`contact_id` IN ({$inSql}) AND cmp.`special_access` = 1 GROUP BY rel.`contact_id`"
        );
        $map = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r['contact_id']] = (int) $r['company_id'];
        }

        return $map;
    }
}
