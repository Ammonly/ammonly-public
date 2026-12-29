<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavResource;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavSyncResult;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavClientInterface;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavContactRecordRepositoryInterface;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Converter\VCardConverter;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Repository\SqlDavContactRecordRepository;
use Exception;
use PDO;

/**
 * Contacts CardDAV Synchronization Application Service across tiers.
 *
 * Coordinates CardDAV push and pull operations with strict record-owner isolation.
 */
final readonly class DavContactSyncService
{
    private DavContactRecordRepositoryInterface $repository;

    public function __construct(
        PDO|DavContactRecordRepositoryInterface $source,
        private DavClientInterface $davClient,
        private VCardConverter $converter,
        ?string $tablePrefix = null,
    ) {
        $this->repository = $source instanceof DavContactRecordRepositoryInterface
            ? $source
            : new SqlDavContactRecordRepository($source, $tablePrefix);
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

        $record = $this->repository->findOwnedContactRecord($contactId, $account->userId);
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
        $this->repository->updateContactSyncMetadata($contactId, $account->userId, $uid, $newEtag);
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

        try {
            $resources = $this->davClient->listResources($account, $account->getAddressBookUrl(), 'addressbook');
        } catch (Exception $e) {
            $result->addError('Failed to list CardDAV resources: ' . $e->getMessage());
            return $result;
        }

        foreach ($resources as $resource) {
            try {
                $this->syncRemoteContact($account, $resource, $result);
            } catch (Exception $e) {
                $result->addError(sprintf('Error syncing contact %s: %s', $resource->uid, $e->getMessage()));
            }
        }

        return $result;
    }

    private function syncRemoteContact(
        DavAccount $account,
        DavResource $resource,
        DavSyncResult $result
    ): void {
        $mapped = $this->converter->toRecord($resource->content, $resource->etag);
        if ($mapped === []) {
            $result->skippedCount++;
            return;
        }

        $internalUid = trim((string) ($mapped['c_name'] ?? ''));
        $existing = $internalUid !== ''
            ? $this->repository->findExistingContactByUid($internalUid, $account->userId)
            : null;
        $existing ??= $this->repository->findExistingContactByUid($resource->uid, $account->userId);

        if ($existing !== null && (string) ($existing['c_etag'] ?? '') === $resource->etag) {
            $result->skippedCount++;
            return;
        }

        $targetExisting = $existing
            ?? $this->repository->findExistingContactByEmail((string) ($mapped['email'] ?? ''), $account->userId);
        if ($targetExisting !== null) {
            $this->repository->updateContactFromRemote((int) $targetExisting['id'], $account->userId, $mapped);
            $result->updatedCount++;
            return;
        }

        $this->repository->insertContactFromRemote($account->userId, $mapped);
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

        return $this->repository->isContactOwnedByUser($contactId, $userId);
    }
}
