<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Dav\Domain\Model\DavAccount;
use App\Modules\Dav\Domain\Model\DavResource;
use App\Modules\Dav\Domain\Model\DavSyncResult;
use App\Modules\Dav\Domain\Repository\DavClientInterface;
use App\Modules\Dav\Infrastructure\Converter\VCardConverter;
use Exception;
use PDO;
use PDOException;

/**
 * Contacts CardDAV Synchronization Application Service across tiers (p_, h_, c_, s_).
 *
 * Coordinates CardDAV push and pull operations with strict record-owner isolation.
 *
 * @package App\Modules\Dav\Application\Service
 */
final readonly class DavContactSyncService
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private DavClientInterface $davClient,
        private VCardConverter $converter,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Pushes a local contact change to the owner's remote CardDAV address book collection.
     *
     * @param int $contactId Record ID in {prefix}mod_contacts_records.
     * @param string $action Action type: create, update, delete.
     * @param DavAccount $account Authenticated user DAV profile.
     * @param array<string, mixed> $snapshot Optional record snapshot.
     */
    public function pushContact(
        int $contactId,
        string $action,
        DavAccount $account,
        array $snapshot = []
    ): void {
        if ($account->userId <= 0) {
            return;
        }

        if ($action === 'delete') {
            $this->handleDeletePush($contactId, $account, $snapshot);
            return;
        }

        $record = $this->findContactRecord($contactId, $account->userId);
        if ($record === null) {
            return;
        }

        $uid = trim((string) ($record['c_name'] ?? ''));
        if ($uid === '' || !preg_match('/^[A-Za-z0-9._:@-]{1,191}$/', $uid)) {
            $uid = sprintf('urn:uuid:%s', bin2hex(random_bytes(16)));
            $record['c_name'] = $uid;
        }

        $vcfContent = $this->converter->toVcf($record);
        $resource = new DavResource($uid, (string) ($record['c_etag'] ?? ''), $vcfContent, 'text/vcard; charset=utf-8');
        $resourceUrl = sprintf('%s%s.vcf', $account->getAddressBookUrl(), rawurlencode($uid));

        $newEtag = $this->davClient->putResource($account, $resourceUrl, $resource);

        $table = $this->tablePrefix . 'mod_contacts_records';
        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
        $activeClause = $this->activeClause($table);
        $sql = sprintf(
            'UPDATE %s SET `c_name` = :c_name, `c_etag` = :etag '
            . 'WHERE `id` = :id AND `owner` = :userId%s',
            $quotedTable,
            $activeClause
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':c_name' => $uid,
            ':etag' => $newEtag,
            ':id' => $contactId,
            ':userId' => $account->userId,
        ]);
    }

    /**
     * Pulls remote contacts from the user's CardDAV personal address book.
     */
    public function pullUserContacts(DavAccount $account): DavSyncResult
    {
        $result = new DavSyncResult();
        if ($account->userId <= 0) {
            return $result;
        }
        $table = $this->tablePrefix . 'mod_contacts_records';

        try {
            $resources = $this->davClient->listResources($account, $account->getAddressBookUrl(), 'addressbook');
        } catch (Exception $e) {
            $result->addError('Failed to list CardDAV resources: ' . $e->getMessage());
            return $result;
        }

        foreach ($resources as $resource) {
            try {
                $this->syncRemoteContact($account, $resource, $table, $result);
            } catch (Exception $e) {
                $result->addError(sprintf('Error syncing contact %s: %s', $resource->uid, $e->getMessage()));
            }
        }

        return $result;
    }

    private function syncRemoteContact(
        DavAccount $account,
        DavResource $resource,
        string $table,
        DavSyncResult $result
    ): void {
        $mapped = $this->converter->toRecord($resource->content, $resource->etag);
        if ($mapped === []) {
            $result->skippedCount++;
            return;
        }

        $internalUid = trim((string) ($mapped['c_name'] ?? ''));
        $existing = ($internalUid !== '' ? $this->findExistingContact($table, $internalUid, $account->userId) : null)
            ?? $this->findExistingContact($table, $resource->uid, $account->userId);

        if ($existing !== null && (string) ($existing['c_etag'] ?? '') === $resource->etag) {
            $result->skippedCount++;
            return;
        }

        $targetExisting = $existing
            ?? $this->matchContactByEmail($table, (string) ($mapped['email'] ?? ''), $account->userId);
        if ($targetExisting !== null) {
            $this->updateContactRecord($table, (int) $targetExisting['id'], $account->userId, $mapped);
            $result->updatedCount++;
            return;
        }

        $this->insertContactRecord($table, $account->userId, $mapped);
        $result->createdCount++;
    }

    /** @param array<string, mixed> $snapshot */
    private function handleDeletePush(int $contactId, DavAccount $account, array $snapshot): void
    {
        if (!$this->isDeleteOwnedByAccount($contactId, $account->userId, $snapshot)) {
            return;
        }
        $uid = trim((string) ($snapshot['c_name'] ?? ''));
        if ($uid !== '' && preg_match('/^[A-Za-z0-9._:@-]{1,191}$/', $uid)) {
            $resourceUrl = sprintf('%s%s.vcf', $account->getAddressBookUrl(), rawurlencode($uid));
            $this->davClient->deleteResource($account, $resourceUrl);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function isDeleteOwnedByAccount(int $contactId, int $userId, array $snapshot): bool
    {
        if (array_key_exists('owner', $snapshot)) {
            return (int) $snapshot['owner'] === $userId;
        }
        if ($contactId <= 0) {
            return false;
        }

        $isOwned = false;
        try {
            $table = $this->tablePrefix . 'mod_contacts_records';
            $stmt = $this->pdo->prepare(sprintf('SELECT `owner` FROM `%s` WHERE `id` = :id LIMIT 1', $table));
            $stmt->execute([':id' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $isOwned = is_array($row) && (int) ($row['owner'] ?? 0) === $userId;
        } catch (PDOException $e) {
            error_log('[DavContactSyncService] Ownership check failed: ' . $e->getMessage());
        }

        return $isOwned;
    }

    /** @return array<string, mixed>|null */
    private function findExistingContact(string $table, string $uid, int $userId): ?array
    {
        $activeClause = $this->activeClause($table);
        $stmt = $this->pdo->prepare(sprintf(
            'SELECT `id`, `c_etag` FROM `%s` '
            . 'WHERE `c_name` = :uid AND `owner` = :userId%s LIMIT 1',
            $table,
            $activeClause
        ));
        $stmt->execute([':uid' => $uid, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function matchContactByEmail(string $table, string $email, int $userId): ?array
    {
        if (trim($email) === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $activeClause = $this->activeClause($table);
        $stmt = $this->pdo->prepare(sprintf(
            'SELECT `id`, `c_name`, `c_etag` FROM `%s` '
            . 'WHERE `email` = :email AND `owner` = :userId%s LIMIT 1',
            $table,
            $activeClause
        ));
        $stmt->execute([':email' => $email, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function findContactRecord(int $contactId, int $userId): ?array
    {
        $table = $this->tablePrefix . 'mod_contacts_records';
        $activeClause = $this->activeClause($table);
        $stmt = $this->pdo->prepare(sprintf(
            'SELECT `id`, `c_name`, `c_etag`, `first_name`, `last_name`, `formatted_name`, `job_title`, '
            . '`email`, `secondary_email`, `phone`, `secondary_phone`, `website`, `c_o`, `birthday`, '
            . '`address_street`, `address_building_number`, `address_apartment_number`, `address_postal_code`, '
            . '`address_city`, `address_country`, `address_latitude`, `address_longitude`, `description` '
            . 'FROM `%s` WHERE `id` = :id AND `owner` = :userId%s LIMIT 1',
            $table,
            $activeClause
        ));
        $stmt->execute([':id' => $contactId, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $data */
    private function updateContactRecord(string $table, int $id, int $userId, array $data): void
    {
        $activeClause = $this->activeClause($table);
        $sql = sprintf(
            'UPDATE `%s` SET `c_name` = :c_name, `c_etag` = :etag, `first_name` = :fname, '
            . '`last_name` = :lname, `formatted_name` = :fn, `job_title` = :jtitle, `email` = :email, '
            . '`secondary_email` = :semail, `phone` = :phone, `secondary_phone` = :sphone, `website` = :site, '
            . '`c_o` = :co, `birthday` = :bday, `address_street` = :astreet, `address_city` = :acity, '
            . '`address_postal_code` = :apcode, `address_country` = :acountry, `address_latitude` = :alat, '
            . '`address_longitude` = :alng, `description` = :descr '
            . 'WHERE `id` = :id AND `owner` = :userId%s',
            $table,
            $activeClause
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':c_name' => $data['c_name'],
            ':etag' => $data['c_etag'],
            ':fname' => $data['first_name'] ?? '',
            ':lname' => $data['last_name'] ?? '',
            ':fn' => $data['formatted_name'] ?? '',
            ':jtitle' => $data['job_title'] ?? '',
            ':email' => $data['email'] ?? '',
            ':semail' => $data['secondary_email'] ?? '',
            ':phone' => $data['phone'] ?? '',
            ':sphone' => $data['secondary_phone'] ?? '',
            ':site' => $data['website'] ?? '',
            ':co' => $data['c_o'] ?? '',
            ':bday' => $data['birthday'] ?? null,
            ':astreet' => $data['address_street'] ?? '',
            ':acity' => $data['address_city'] ?? '',
            ':apcode' => $data['address_postal_code'] ?? '',
            ':acountry' => $data['address_country'] ?? '',
            ':alat' => $data['address_latitude'] ?? null,
            ':alng' => $data['address_longitude'] ?? null,
            ':descr' => $data['description'] ?? '',
            ':id' => $id,
            ':userId' => $userId,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function insertContactRecord(string $table, int $userId, array $data): void
    {
        $sql = sprintf(
            'INSERT INTO `%s` (`c_name`, `c_etag`, `first_name`, `last_name`, `formatted_name`, `job_title`, '
            . '`email`, `secondary_email`, `phone`, `secondary_phone`, `website`, `c_o`, `birthday`, '
            . '`address_street`, `address_city`, `address_postal_code`, `address_country`, `address_latitude`, '
            . '`address_longitude`, `description`, `created_by`, `owner`) '
            . 'VALUES (:c_name, :etag, :fname, :lname, :fn, :jtitle, :email, :semail, :phone, :sphone, :site, '
            . ':co, :bday, :astreet, :acity, :apcode, :acountry, :alat, :alng, :descr, :c_by, :c_owner)',
            $table
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':c_name' => $data['c_name'],
            ':etag' => $data['c_etag'],
            ':fname' => $data['first_name'] ?? '',
            ':lname' => $data['last_name'] ?? '',
            ':fn' => $data['formatted_name'] ?? '',
            ':jtitle' => $data['job_title'] ?? '',
            ':email' => $data['email'] ?? '',
            ':semail' => $data['secondary_email'] ?? '',
            ':phone' => $data['phone'] ?? '',
            ':sphone' => $data['secondary_phone'] ?? '',
            ':site' => $data['website'] ?? '',
            ':co' => $data['c_o'] ?? '',
            ':bday' => $data['birthday'] ?? null,
            ':astreet' => $data['address_street'] ?? '',
            ':acity' => $data['address_city'] ?? '',
            ':apcode' => $data['address_postal_code'] ?? '',
            ':acountry' => $data['address_country'] ?? '',
            ':alat' => $data['address_latitude'] ?? null,
            ':alng' => $data['address_longitude'] ?? null,
            ':descr' => $data['description'] ?? '',
            ':c_by' => $userId,
            ':c_owner' => $userId,
        ]);
    }

    private function activeClause(string $table): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access') ? ' AND `special_access` = 1' : '';
    }
}
