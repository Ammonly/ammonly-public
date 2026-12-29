<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsCustomerEmailVerificationRepository;
use PDO;

/** Inbound `Workspace -> CMS` read-model projector for `#45 Companies`, `#47 Contacts`, and `#70 Sales Invoices`. */
final readonly class SqlCmsCompanyAndInvoiceProjector
{
    private const string ORDER_RECENT_SQL = 'ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim';

    private SqlCmsInvoiceMirrorProjector $invoiceProjector;

    public function __construct(
        private SqlCmsErpMirrorSyncRepository $repo,
        ?SqlCmsInvoiceMirrorProjector $invoiceProjector = null
    ) {
        $this->invoiceProjector = $invoiceProjector ?? new SqlCmsInvoiceMirrorProjector($repo);
    }

    public function projectWorkspaceCompaniesAndContactsToCms(int $limit = 100): int
    {
        return SyncExecutionContext::runSuppressed(
            fn(): int => $this->syncWorkspaceCompaniesToCms($limit) + $this->syncWorkspaceContactsToCms($limit)
        );
    }

    public function projectWorkspaceInvoicesToCms(int $limit = 100): int
    {
        return $this->invoiceProjector->projectWorkspaceInvoicesToCms($limit);
    }

    private function syncWorkspaceCompaniesToCms(int $limit): int
    {
        $wsCompaniesTbl = AppTier::workspace()->moduleTable('companies');
        $cmsCompaniesTbl = AppTier::cms()->moduleTable('companies');
        if (!$this->repo->tableExists($wsCompaniesTbl) || !$this->repo->tableExists($cmsCompaniesTbl)) {
            return 0;
        }
        $pdo = $this->repo->getPdo();
        [$existingByWsId, $existingByVat] = $this->preloadExistingCmsCompanies($pdo, $cmsCompaniesTbl);
        $linkedIds = array_keys($existingByWsId);
        $wsCols = SqlTableSchemaHelper::getTableColumns($pdo, $wsCompaniesTbl);
        $optCredit = isset($wsCols['credit_limit_gross']) ? ', `credit_limit_gross`' : '';
        $optTerms = isset($wsCols['payment_term_days']) ? ', `payment_term_days`' : '';

        $clauses = ['`is_shared` = 1'];
        $params = [];
        if ($linkedIds !== []) {
            $clauses[] = '`id` IN (' . implode(',', array_map('intval', array_slice($linkedIds, 0, 500))) . ')';
        }
        foreach (array_slice(array_keys($existingByVat), 0, 200) as $idx => $normVat) {
            $ph = ':v' . $idx;
            $clauses[] = "`tax_identifier` = {$ph}";
            $params[$ph] = $normVat;
        }
        $whereSql = '(' . implode(' OR ', $clauses) . ')';
        $stmt = $pdo->prepare(
            'SELECT `id`, `name`, `tax_identifier`, `status`, `email`, `phone`, `address_street`, '
            . '`address_building_number`, `address_apartment_number`, `address_postal_code`, '
            . "`address_city`, `address_country`, `special_access`, `is_shared`{$optCredit}{$optTerms} "
            . "FROM `{$wsCompaniesTbl}` WHERE {$whereSql} " . self::ORDER_RECENT_SQL
        );
        foreach ($params as $ph => $val) {
            $stmt->bindValue($ph, $val);
        }
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $count = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $wsId = (int) $r['id'];
            $normVat = SqlCmsErpMirrorSyncRepository::normalizeTaxId((string) ($r['tax_identifier'] ?? ''));
            $existingId = $existingByWsId[$wsId] ?? ($normVat !== '' ? ($existingByVat[$normVat] ?? 0) : 0);
            $savedId = $this->upsertCmsCompanyMirror($pdo, $cmsCompaniesTbl, $r, $existingId);
            $this->repo->recordIdentityMapping('companies', $wsId, 'cms_companies', $savedId);
            $existingByWsId[$wsId] = $savedId;
            if ($normVat !== '') {
                $existingByVat[$normVat] = $savedId;
            }
            $count++;
        }

        return $count;
    }

    /**
     * A company Workspace staff shared with CMS is curated data (`is_verified = 1`); a row that is merely
     * linked to a self-declared checkout company keeps its unverified state.
     *
     * @param array<string, mixed> $r
     */
    private function upsertCmsCompanyMirror(PDO $cmsPdo, string $cmsCompaniesTbl, array $r, int $existingId): int
    {
        $vat = trim((string) ($r['tax_identifier'] ?? ''));
        $cc = strtoupper(trim((string) ($r['address_country'] ?? '')));
        $sa = ((int) ($r['special_access'] ?? 1) === 1 && (string) ($r['status'] ?? 'active') !== 'inactive') ? 1 : 0;
        $params = [
            ':nm' => (string) $r['name'], ':vat' => $vat,
            ':cc' => strlen($cc) === 2 ? $cc : '', ':str' => $r['address_street'] ?? null,
            ':bld' => $r['address_building_number'] ?? null, ':apt' => $r['address_apartment_number'] ?? null,
            ':pst' => $r['address_postal_code'] ?? null, ':cty' => $r['address_city'] ?? null,
            ':em' => $r['email'] ?? null, ':ph' => $r['phone'] ?? null,
            ':cred' => isset($r['credit_limit_gross']) ? (float) $r['credit_limit_gross'] : null,
            ':trm' => isset($r['payment_term_days']) ? (int) $r['payment_term_days'] : null, ':sa' => $sa,
            ':ver' => (int) ($r['is_shared'] ?? 0) === 1 ? 1 : 0,
        ];
        if ($existingId > 0) {
            $cmsPdo->prepare(
                "UPDATE `{$cmsCompaniesTbl}` SET `company_name` = :nm, "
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
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsCompaniesTbl}` (`company_name`, `vat_id`, `country_code`, "
            . '`street`, `building_number`, `apartment_number`, `postal_code`, `city`, `email`, `phone`, '
            . '`credit_limit_gross`, `payment_term_days`, `special_access`, `is_verified`) '
            . 'VALUES (:nm, :vat, :cc, :str, :bld, :apt, :pst, :cty, :em, :ph, :cred, :trm, :sa, :ver)'
        )->execute($params);

        return (int) $cmsPdo->lastInsertId();
    }

    private function syncWorkspaceContactsToCms(int $limit): int
    {
        $wsContactsTbl = AppTier::workspace()->moduleTable('contacts');
        $cmsContactsTbl = AppTier::cms()->moduleTable('contacts');
        if (!$this->repo->tableExists($wsContactsTbl) || !$this->repo->tableExists($cmsContactsTbl)) {
            return 0;
        }
        $pdo = $this->repo->getPdo();
        $cCols = SqlTableSchemaHelper::getTableColumns($pdo, $wsContactsTbl);
        if (!isset($cCols['is_shared'])) {
            return 0;
        }

        [$existingByWsId, $existingByEmail] = $this->preloadExistingCmsContacts($pdo, $cmsContactsTbl);
        $rows = $this->fetchCandidateWorkspaceContacts(
            $pdo, $wsContactsTbl, $limit, array_keys($existingByWsId), array_keys($existingByEmail)
        );
        $compMap = $rows !== [] ? $this->repo->preloadCompanyIdMap() : [];
        $wsCompanyByContact = $this->preloadPrimaryWorkspaceCompanyByContact($pdo, array_column($rows, 'id'));
        $emails = array_values(array_unique(array_map(
            static fn(array $r): string => strtolower(trim((string) $r['email'])),
            $rows
        )));
        $matchingUsers = $this->preloadMatchingCmsUserEmails($pdo, $emails);

        $count = 0;
        foreach ($rows as $r) {
            $wsId = (int) $r['id'];
            $email = strtolower(trim((string) $r['email']));
            $existingId = $existingByWsId[$wsId] ?? ($existingByEmail[$email] ?? 0);
            $wsCompId = $wsCompanyByContact[$wsId] ?? null;
            $cmsCompId = $wsCompId !== null ? ($compMap[$wsCompId] ?? null) : null;
            $savedId = $this->upsertCmsContactMirror(
                $pdo, $cmsContactsTbl, $r, $existingId, $cmsCompId, isset($matchingUsers[$email])
            );
            if ($savedId !== null) {
                $this->repo->recordIdentityMapping('contacts', $wsId, 'cms_contacts', $savedId);
                $existingByWsId[$wsId] = $savedId;
                $existingByEmail[$email] = $savedId;
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param list<int>    $existingWsContactIds
     * @param list<string> $existingEmails
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateWorkspaceContacts(
        PDO $wsPdo, string $wsContactsTbl, int $limit, array $existingWsContactIds, array $existingEmails
    ): array {
        $clauses = ['(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)'];
        $params = [];
        if ($existingWsContactIds !== []) {
            $idsSql = implode(',', array_map('intval', array_slice($existingWsContactIds, 0, 500)));
            $clauses[] = "`id` IN ({$idsSql})";
        }
        foreach (array_slice($existingEmails, 0, 200) as $idx => $em) {
            $ph = ':em' . $idx;
            $clauses[] = "LOWER(`email`) = {$ph}";
            $params[$ph] = $em;
        }
        $shareClause = '(' . implode(' OR ', $clauses) . ')';
        $stmt = $wsPdo->prepare(
            'SELECT `id`, `first_name`, `last_name`, `email`, `phone`, `address_street`, '
            . '`address_building_number`, `address_apartment_number`, `address_postal_code`, '
            . '`address_city`, `address_country`, `is_shared`, `special_access` '
            . "FROM `{$wsContactsTbl}` WHERE `email` IS NOT NULL AND TRIM(`email`) <> '' "
            . "AND {$shareClause} " . self::ORDER_RECENT_SQL
        );
        foreach ($params as $ph => $val) {
            $stmt->bindValue($ph, $val);
        }
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $r */
    private function upsertCmsContactMirror(
        PDO $cmsPdo,
        string $cmsContactsTbl,
        array $r,
        int $existingId,
        ?int $cmsCompId,
        bool $hasCmsUser
    ): ?int {
        $cmsUsersTable = AppTier::cms()->moduleTable('users');
        $email = strtolower(trim((string) $r['email']));
        $wsAccess = (int) ($r['special_access'] ?? 1);
        $isShared = (int) ($r['is_shared'] ?? 0) === 1;
        $isActiveShared = $isShared && $wsAccess === 1;

        if ($existingId <= 0 && (!$isActiveShared || ($cmsCompId === null && !$hasCmsUser))) {
            return null;
        }

        $targetAccess = $this->resolveTargetAccess($isActiveShared, $wsAccess);
        $cc = strtoupper(trim((string) ($r['address_country'] ?? '')));
        $params = [
            ':scmp' => $cmsCompId, ':b2b' => ($cmsCompId !== null && $isActiveShared) ? 1 : 0,
            ':fn' => (string) $r['first_name'], ':ln' => (string) $r['last_name'], ':em' => $email,
            ':ph' => $r['phone'] ?? null, ':str' => $r['address_street'] ?? null,
            ':bld' => $r['address_building_number'] ?? null, ':apt' => $r['address_apartment_number'] ?? null,
            ':pst' => $r['address_postal_code'] ?? null, ':cty' => $r['address_city'] ?? null,
            ':cc' => strlen($cc) === 2 ? $cc : '', ':sa' => $targetAccess,
        ];
        if ($existingId > 0) {
            $cmsPdo->prepare(
                "UPDATE `{$cmsContactsTbl}` SET `company_id` = COALESCE(:scmp, `company_id`), "
                . "`is_b2b_verified` = CASE WHEN :b2b <> '0' THEN 1 ELSE `is_b2b_verified` END, "
                . '`first_name` = :fn, `last_name` = :ln, `email` = :em, `phone` = COALESCE(:ph, `phone`), '
                . '`street` = COALESCE(:str, `street`), `building_number` = COALESCE(:bld, `building_number`), '
                . '`apartment_number` = COALESCE(:apt, `apartment_number`), '
                . '`postal_code` = COALESCE(:pst, `postal_code`), `city` = COALESCE(:cty, `city`), '
                . '`country_code` = :cc, `special_access` = :sa WHERE `id` = :id'
            )->execute($params + [':id' => $existingId]);
            $savedId = $existingId;
        } else {
            $cmsPdo->prepare(
                "INSERT INTO `{$cmsContactsTbl}` (`company_id`, `is_b2b_verified`, "
                . '`first_name`, `last_name`, `email`, `phone`, `street`, `building_number`, `apartment_number`, '
                . '`postal_code`, `city`, `country_code`, `special_access`) '
                . 'VALUES (:scmp, :b2b, :fn, :ln, :em, :ph, :str, :bld, :apt, :pst, :cty, :cc, :sa)'
            )->execute($params);
            $savedId = (int) $cmsPdo->lastInsertId();
        }

        if ($cmsCompId !== null && $wsAccess === 1 && $isShared && $this->repo->tableExists($cmsUsersTable)) {
            $verGuard = SqlCmsCustomerEmailVerificationRepository
                ::buildVerifiedUserSqlPredicate($cmsPdo, "`{$cmsUsersTable}`");
            $uCols = SqlTableSchemaHelper::getTableColumns($cmsPdo, $cmsUsersTable);
            $b2bVerSet = isset($uCols['b2b_membership_verified']) ? ', `b2b_membership_verified` = 1' : '';
            $cmsPdo->prepare(
                "UPDATE `{$cmsUsersTable}` SET `company_id` = :scmp, "
                . "`account_type` = 'b2b'{$b2bVerSet} WHERE LOWER(`email`) = :em AND `special_access` = 1" . $verGuard
            )->execute([':scmp' => $cmsCompId, ':em' => $email]);
        }

        return $savedId;
    }

    private function resolveTargetAccess(bool $isActiveShared, int $wsAccess): int
    {
        if ($isActiveShared) {
            return 1;
        }

        return $wsAccess !== 1 ? $wsAccess : 0;
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingCmsCompanies(PDO $cmsPdo, string $cmsCompaniesTbl): array
    {
        $byWsId = $this->repo->preloadIdentityMapPairs('companies', 'cms_companies');
        $byVat = [];
        $cols = SqlTableSchemaHelper::getTableColumns($cmsPdo, $cmsCompaniesTbl);
        $verCol = isset($cols['is_verified']) ? ', `is_verified`' : '';
        $stmt = $cmsPdo->query("SELECT `id`, `vat_id`{$verCol} FROM `{$cmsCompaniesTbl}`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $cid = (int) $r['id'];
            $normVat = SqlCmsErpMirrorSyncRepository::normalizeTaxId((string) ($r['vat_id'] ?? ''));
            if ($normVat !== '') {
                $byVat[$normVat] = $cid;
            }
        }

        return [$byWsId, $byVat];
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingCmsContacts(PDO $cmsPdo, string $cmsContactsTbl): array
    {
        $byWsId = $this->repo->preloadIdentityMapPairs('contacts', 'cms_contacts');
        $byEmail = [];
        $stmt = $cmsPdo->query("SELECT `id`, `email` FROM `{$cmsContactsTbl}`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $em = strtolower(trim((string) ($r['email'] ?? '')));
            if ($em !== '') {
                $byEmail[$em] = (int) $r['id'];
            }
        }

        return [$byWsId, $byEmail];
    }

    /**
     * @param list<string> $emails
     * @return array<string, true>
     */
    private function preloadMatchingCmsUserEmails(PDO $cmsPdo, array $emails): array
    {
        $usersTbl = AppTier::cms()->moduleTable('users');
        if ($emails === [] || !$this->repo->tableExists($usersTbl)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($emails), '?'));
        $stmt = $cmsPdo->prepare("SELECT `email` FROM `{$usersTbl}` WHERE LOWER(`email`) IN ({$ph})");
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

    /**
     * @param list<mixed> $contactIds
     * @return array<int, int>
     */
    private function preloadPrimaryWorkspaceCompanyByContact(PDO $wsPdo, array $contactIds): array
    {
        $relTbl = AppTier::workspace()->relationTable('companies_contacts_records');
        $companiesTbl = AppTier::workspace()->moduleTable('companies');
        if ($contactIds === [] || !$this->repo->tableExists($relTbl)) {
            return [];
        }
        $inSql = implode(',', array_map('intval', $contactIds));
        $stmt = $wsPdo->query(
            'SELECT rel.`contact_id`, MIN(rel.`company_id`) AS `company_id` '
            . "FROM `{$relTbl}` rel INNER JOIN `{$companiesTbl}` cmp ON cmp.`id` = rel.`company_id` "
            . "WHERE rel.`contact_id` IN ({$inSql}) AND cmp.`special_access` = 1 GROUP BY rel.`contact_id`"
        );
        $map = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r['contact_id']] = (int) $r['company_id'];
        }

        return $map;
    }
}
