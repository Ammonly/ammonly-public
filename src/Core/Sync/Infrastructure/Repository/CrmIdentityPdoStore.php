<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\FuzzyEntityNameTokenizer;
use App\Core\Sync\Application\Service\CrmIdentityResolverService;
use App\Core\Sync\Application\Service\SyncDuplicateConflictResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Domain\Validation\PhoneNumberParserService;
use PDO;
use PDOException;

/**
 * Local SQL exact-match resolver and race-safe upserter for CRM companies and contacts.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class CrmIdentityPdoStore
{
    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    private ?int $resolvedOwnerId = null;

    /** @return list<string> */
    private static function knownTables(): array
    {
        $crm = AppTier::crm();

        return [
            $crm->moduleTable('companies'),
            $crm->moduleTable('contacts'),
            $crm->relationTable('companies_contacts_records'),
            AppTier::panel()->coreTable('settings_records'),
        ];
    }

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $fallbackOwnerId = 1,
    ) {
    }

    public function resolveDefaultOwnerId(): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($this->resolvedOwnerId !== null) {
            return $this->resolvedOwnerId;
        }

        $owner = max(1, $this->fallbackOwnerId);
        if ($this->tableExists(AppTier::panel()->coreTable('settings_records'))) {
            try {
                $stmt = $this->pdo->prepare(
                    "SELECT `setting_value` FROM `{$panelPrefix}core_settings_records`"
                    . " WHERE `setting_key` = 'sync.default_crm_owner_id' LIMIT 1"
                );
                $stmt->execute();
                $val = $stmt->fetchColumn();
                if ($val !== false && is_numeric($val) && (int) $val > 0) {
                    $owner = (int) $val;
                }
            } catch (PDOException) {
                $owner = max(1, $this->fallbackOwnerId);
            }
        }

        return $this->resolvedOwnerId = $owner;
    }

    public function canResolveCompanies(): bool
    {
        return $this->tableExists(AppTier::crm()->moduleTable('companies'));
    }

    public function canResolveContacts(): bool
    {
        return $this->tableExists(AppTier::crm()->moduleTable('contacts'));
    }

    public function recordExists(string $table, int $id): bool
    {
        if (!$this->tableExists($table) || $id <= 0) {
            return true;
        }
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);

        return $stmt->fetchColumn() !== false;
    }

    public function findExistingCompanyId(string $name, string $normVat): ?int
    {
        return $this->findCompany($name, $normVat);
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateCompany(
        string $name,
        string $rawVat,
        string $normVat,
        array $cleanData,
        bool $isSharedOnCreate = true,
    ): ?int {
        $resolved = $this->findCompany($name, $normVat);
        if ($resolved === null) {
            try {
                $resolved = $this->insertCompany($name, $rawVat, $cleanData, $isSharedOnCreate);
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    $resolved = $this->findCompany($name, $normVat);
                } else {
                    error_log('[CrmIdentityPdoStore] CRM company upsert error: ' . $e->getMessage());
                }
            }
        }

        return $resolved;
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateContact(
        string $firstName,
        string $lastName,
        string $normEmail,
        ?string $phone,
        ?int $crmCompanyId,
        array $cleanData
    ): ?int {
        unset($crmCompanyId);
        $resolved = $this->findContact($normEmail);
        if ($resolved !== null) {
            $this->backfillExistingContactDetails($resolved, $phone, $cleanData);

            return $resolved;
        }
        try {
            $resolved = $this->insertContact($firstName, $lastName, $normEmail, $phone, $cleanData);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                $resolved = $this->findContact($normEmail);
            } else {
                error_log('[CrmIdentityPdoStore] CRM contact upsert error: ' . $e->getMessage());
            }
        }

        return $resolved;
    }

    /** @param array<string, mixed> $cleanData */
    private function backfillExistingContactDetails(int $contactId, ?string $phone, array $cleanData): void
    {
        $crmPrefix = AppTier::crm()->prefix();
        $region = PhoneNumberParserService::resolveRegion(null, $cleanData);
        $rawPh = trim((string) ($phone ?? ''));
        $ph = $rawPh !== '' ? PhoneNumberParserService::normalizeForStorage($rawPh, $region) : '';
        $str = trim((string) ($cleanData['street'] ?? ''));
        $cty = trim((string) ($cleanData['city'] ?? ''));
        if ($ph === '' && $str === '' && $cty === '') {
            return;
        }
        $this->pdo->prepare(
            "UPDATE `{$crmPrefix}mod_contacts_records` SET "
            . "`phone` = CASE WHEN (`phone` IS NULL OR TRIM(`phone`) = '') AND :ph <> '' THEN :ph2 ELSE `phone` END, "
            . "`address_street` = CASE WHEN (`address_street` IS NULL OR TRIM(`address_street`) = '') AND :st <> '' "
            . 'THEN :st2 ELSE `address_street` END, '
            . "`address_city` = CASE WHEN (`address_city` IS NULL OR TRIM(`address_city`) = '') AND :ct <> '' "
            . 'THEN :ct2 ELSE `address_city` END WHERE `id` = :id'
        )->execute([
            ':ph' => $ph, ':ph2' => $ph, ':st' => $str, ':st2' => $str,
            ':ct' => $cty, ':ct2' => $cty, ':id' => $contactId,
        ]);
    }

    public function linkCompanyAndContact(?int $crmCompanyId, int $crmContactId): void
    {
        $crmPrefix = AppTier::crm()->prefix();
        if (
            $crmCompanyId === null
            || $crmCompanyId <= 0
            || $crmContactId <= 0
            || !$this->tableExists(AppTier::crm()->relationTable('companies_contacts_records'))
        ) {
            return;
        }

        $sql = $this->isSqlite()
            ? "INSERT OR IGNORE INTO `{$crmPrefix}rel_companies_contacts_records` (`company_id`, `contact_id`) "
                . "VALUES (:c, :k)"
            : "INSERT IGNORE INTO `{$crmPrefix}rel_companies_contacts_records` (`company_id`, `contact_id`) "
                . "VALUES (:c, :k)";
        $this->pdo->prepare($sql)->execute([':c' => $crmCompanyId, ':k' => $crmContactId]);
    }

    private function findCompany(string $name, string $normVat): ?int
    {
        $crmPrefix = AppTier::crm()->prefix();
        if ($normVat !== '') {
            $stripped = (string) preg_replace('/^[A-Z]{2}/i', '', $normVat);
            $idxStmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$crmPrefix}mod_companies_records` "
                . 'WHERE `tax_identifier` IN (:v1, :v2) LIMIT 1'
            );
            $idxStmt->execute([':v1' => $normVat, ':v2' => $stripped]);
            $fastId = $idxStmt->fetchColumn();
            if ($fastId !== false && (int) $fastId > 0) {
                return (int) $fastId;
            }
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$crmPrefix}mod_companies_records`"
                . " WHERE REPLACE(REPLACE(UPPER(TRIM(`tax_identifier`)), '-', ''), ' ', '') = :vat LIMIT 1"
            );
            $stmt->execute([':vat' => $normVat]);
            $id = $stmt->fetchColumn();
            return ($id !== false && (int) $id > 0) ? (int) $id : null;
        }

        $stmt = $this->pdo->prepare(
            "SELECT `id`, `name` FROM `{$crmPrefix}mod_companies_records`"
            . " WHERE (`tax_identifier` IS NULL OR TRIM(`tax_identifier`) = '') LIMIT 250"
        );
        $stmt->execute();
        $normTarget = CrmIdentityResolverService::normalizeCompanyName($name);
        $matchedId = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $cand) {
            $candName = (string) ($cand['name'] ?? '');
            if (
                CrmIdentityResolverService::normalizeCompanyName($candName) === $normTarget
                || FuzzyEntityNameTokenizer::evaluateSimilarity($name, $candName)['score'] >= 95
            ) {
                $matchedId = (int) $cand['id'];
                break;
            }
        }

        return $matchedId;
    }

    /** @param array<string, mixed> $cleanData */
    private function insertCompany(string $name, string $rawVat, array $cleanData, bool $isShared = true): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $ownerId = $this->resolveDefaultOwnerId();
        $hasShared = $this->hasColumn(AppTier::crm()->moduleTable('companies'), 'is_shared');
        $sharedCol = $hasShared ? ', `is_shared`' : '';
        $sharedFlag = $isShared ? ', 1' : ', 0';
        $sharedVal = $hasShared ? $sharedFlag : '';
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$crmPrefix}mod_companies_records` (`name`, `tax_identifier`, `status`, `address_country`, "
            . '`address_street`, `address_building_number`, `address_apartment_number`, `address_postal_code`, '
            . "`address_city`, `email`, `phone`, `created_by`, `owner`{$sharedCol}) VALUES ("
            . ":name, :tax, :status, :cc, :str, :bld, :apt, :post, :city, :email, :phone, :cb, :own{$sharedVal})"
        );
        $region = PhoneNumberParserService::resolveRegion(null, $cleanData);
        $rawPhone = trim((string) ($cleanData['phone'] ?? ''));
        $normPhone = $rawPhone !== '' ? PhoneNumberParserService::normalizeForStorage($rawPhone, $region) : '';
        $taxVal = trim($rawVat) !== '' ? trim($rawVat) : null;
        $emailVal = strtolower(trim((string) ($cleanData['email'] ?? '')));
        $stmt->execute([
            ':name'   => $name,
            ':tax'    => $taxVal,
            ':status' => 'active',
            ':cc'     => (string) ($cleanData['company_country'] ?? $cleanData['country'] ?? ''),
            ':str'    => (string) ($cleanData['company_street'] ?? $cleanData['street'] ?? ''),
            ':bld'    => (string) ($cleanData['company_building_number'] ?? $cleanData['building_number'] ?? ''),
            ':apt'    => (string) ($cleanData['company_apartment_number'] ?? ''),
            ':post'   => (string) ($cleanData['company_postal_code'] ?? $cleanData['postal_code'] ?? ''),
            ':city'   => (string) ($cleanData['company_city'] ?? $cleanData['city'] ?? ''),
            ':email'  => $emailVal,
            ':phone'  => $normPhone,
            ':cb'     => $ownerId,
            ':own'    => $ownerId,
        ]);
        $newId = (int) $this->pdo->lastInsertId();
        (new SyncDuplicateConflictResolverService($this->pdo))->syncDirectRecordFingerprints(
            AppTier::crm(),
            'companies',
            $newId,
            ['name' => $name, 'tax_identifier' => $taxVal, 'email' => $emailVal, 'phone' => $normPhone]
        );

        return $newId;
    }

    private function findContact(string $normEmail): ?int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$crmPrefix}mod_contacts_records` WHERE LOWER(TRIM(`email`)) = :email LIMIT 1"
        );
        $stmt->execute([':email' => $normEmail]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    /** @param array<string, mixed> $cleanData */
    private function insertContact(
        string $firstName,
        string $lastName,
        string $normEmail,
        ?string $phone,
        array $cleanData
    ): int {
        $crmPrefix = AppTier::crm()->prefix();
        $ownerId = $this->resolveDefaultOwnerId();
        $hasShared = $this->hasColumn(AppTier::crm()->moduleTable('contacts'), 'is_shared');
        $sharedCol = $hasShared ? ', `is_shared`' : '';
        $sharedVal = $hasShared ? ', 1' : '';
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$crmPrefix}mod_contacts_records` (`first_name`, `last_name`, `formatted_name`, `c_o`, "
            . '`parent_id`, `email`, `phone`, `address_street`, `address_building_number`, '
            . "`address_postal_code`, `address_city`, `address_country`, `created_by`, `owner`{$sharedCol}) "
            . "VALUES (:fn, :ln, :fnm, :co, NULL, :email, :phone, :str, :bld, :post, :city, :cc, :cb, :own{$sharedVal})"
        );
        $region = PhoneNumberParserService::resolveRegion(null, $cleanData);
        $rawPhone = trim((string) ($phone ?? ''));
        $normPhone = $rawPhone !== '' ? PhoneNumberParserService::normalizeForStorage($rawPhone, $region) : null;
        $stmt->execute([
            ':fn'    => trim($firstName),
            ':ln'    => trim($lastName),
            ':fnm'   => trim(trim($firstName) . ' ' . trim($lastName)),
            ':co'    => !empty($cleanData['company_name']) ? (string) $cleanData['company_name'] : null,
            ':email' => $normEmail,
            ':phone' => $normPhone,
            ':str'   => (string) ($cleanData['street'] ?? ''),
            ':bld'   => (string) ($cleanData['building_number'] ?? ''),
            ':post'  => (string) ($cleanData['postal_code'] ?? ''),
            ':city'  => (string) ($cleanData['city'] ?? ''),
            ':cc'    => (string) ($cleanData['country'] ?? ''),
            ':cb'    => $ownerId,
            ':own'   => $ownerId,
        ]);
        $newId = (int) $this->pdo->lastInsertId();
        (new SyncDuplicateConflictResolverService($this->pdo))->syncDirectRecordFingerprints(
            AppTier::crm(),
            'contacts',
            $newId,
            ['email' => $normEmail, 'phone' => $normPhone]
        );

        return $newId;
    }

    private function tableExists(string $table): bool
    {
        if (!in_array($table, self::knownTables(), true)) {
            return false;
        }
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }
        $sql = $this->isSqlite()
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $this->tableExistsCache[$table] = ($stmt->fetchColumn() !== false);
    }

    private function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private function hasColumn(string $table, string $column): bool
    {
        $sql = $this->isSqlite() ? "PRAGMA table_info(`{$table}`)" : "SHOW COLUMNS FROM `{$table}`";
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return false;
        }
        $key = $this->isSqlite() ? 'name' : 'Field';
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($row[$key]) && strtolower((string) $row[$key]) === strtolower($column)) {
                return true;
            }
        }

        return false;
    }
}
