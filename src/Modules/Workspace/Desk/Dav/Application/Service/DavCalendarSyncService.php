<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Domain\Model\DavAccount;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavResource;
use App\Modules\Workspace\Desk\Dav\Domain\Model\DavSyncResult;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavCalendarRecordRepositoryInterface;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavClientInterface;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Converter\ICalendarConverter;
use App\Modules\Workspace\Desk\Dav\Infrastructure\Repository\SqlDavCalendarRecordRepository;
use Exception;
use PDO;

/**
 * Calendar DAV Synchronization Application Service across tiers.
 *
 * Coordinates CalDAV push and pull operations with strict record-owner isolation.
 */
final readonly class DavCalendarSyncService
{
    private DavCalendarRecordRepositoryInterface $repository;

    public function __construct(
        PDO|DavCalendarRecordRepositoryInterface $source,
        private DavClientInterface $davClient,
        private ICalendarConverter $converter,
        ?string $tablePrefix = null,
    ) {
        $this->repository = $source instanceof DavCalendarRecordRepositoryInterface
            ? $source
            : new SqlDavCalendarRecordRepository($source, $tablePrefix);
    }

    /**
     * Pushes a local calendar event change to the owner's remote CalDAV collection.
     *
     * @param int $calendarId Record ID in {prefix}mod_calendar_records.
     * @param string $action Action type: create, update, delete.
     * @param DavAccount $account Authenticated user DAV profile.
     * @param array<string, mixed> $snapshot Optional record snapshot.
     */
    public function pushEvent(
        int $calendarId,
        string $action,
        DavAccount $account,
        array $snapshot = []
    ): void {
        if ($account->userId <= 0) {
            return;
        }

        if ($action === 'delete') {
            $this->handleDeletePush($calendarId, $account, $snapshot);
            return;
        }

        $record = $this->repository->findOwnedCalendarRecord($calendarId, $account->userId);
        if ($record === null) {
            return;
        }

        $uid = trim((string) ($record['c_uid'] ?? ''));
        if ($uid === '' || !preg_match('/^[A-Za-z0-9._:@-]{1,191}$/', $uid)) {
            $uid = sprintf('%s@ammonly.local', bin2hex(random_bytes(16)));
            $record['c_uid'] = $uid;
        }

        $sequence = ((int) ($record['sequence'] ?? 0)) + 1;
        $record['sequence'] = $sequence;

        $icsContent = $this->converter->toIcs($record);
        $etag = (string) ($record['c_etag'] ?? '');
        $resource = new DavResource($uid, $etag, $icsContent, 'text/calendar; charset=utf-8');
        $resourceUrl = sprintf('%s%s.ics', $account->getCalendarUrl(), rawurlencode($uid));

        $newEtag = $this->davClient->putResource($account, $resourceUrl, $resource);
        $this->repository->updateCalendarSyncMetadata($calendarId, $account->userId, $uid, $newEtag, $sequence);
    }

    /**
     * Pulls remote calendar changes from the user's CalDAV personal calendar.
     */
    public function pullUserCalendar(DavAccount $account): DavSyncResult
    {
        $result = new DavSyncResult();
        if ($account->userId <= 0) {
            return $result;
        }

        try {
            $resources = $this->davClient->listResources($account, $account->getCalendarUrl(), 'calendar');
        } catch (Exception $e) {
            $result->addError('Failed to list CalDAV resources: ' . $e->getMessage());
            return $result;
        }

        foreach ($resources as $resource) {
            try {
                $this->syncRemoteResource($account, $resource, $result);
            } catch (Exception $e) {
                $result->addError(sprintf('Error syncing event %s: %s', $resource->uid, $e->getMessage()));
            }
        }

        return $result;
    }

    private function syncRemoteResource(
        DavAccount $account,
        DavResource $resource,
        DavSyncResult $result
    ): void {
        $mapped = $this->converter->toRecord($resource->content, $resource->etag);
        if ($mapped === []) {
            $result->skippedCount++;
            return;
        }

        $internalUid = trim((string) ($mapped['c_uid'] ?? ''));
        $lookupUids = array_values(array_unique(array_filter([$internalUid, $resource->uid])));
        $existing = $this->repository->findExistingCalendarByUids($lookupUids, $account->userId);

        if ($existing !== null && (string) ($existing['c_etag'] ?? '') === $resource->etag) {
            $result->skippedCount++;
            return;
        }

        if ($existing !== null) {
            $this->repository->updateCalendarFromRemote((int) $existing['id'], $account->userId, $mapped);
            $result->updatedCount++;
        } else {
            $this->repository->insertCalendarFromRemote($account->userId, $mapped);
            $result->createdCount++;
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function handleDeletePush(int $calendarId, DavAccount $account, array $snapshot): void
    {
        if (!$this->isDeleteOwnedByAccount($calendarId, $account->userId, $snapshot)) {
            return;
        }
        $uid = trim((string) ($snapshot['c_uid'] ?? ''));
        if ($uid !== '' && preg_match('/^[A-Za-z0-9._:@-]{1,191}$/', $uid)) {
            $resourceUrl = sprintf('%s%s.ics', $account->getCalendarUrl(), rawurlencode($uid));
            $this->davClient->deleteResource($account, $resourceUrl);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function isDeleteOwnedByAccount(int $calendarId, int $userId, array $snapshot): bool
    {
        if (array_key_exists('owner', $snapshot)) {
            return (int) $snapshot['owner'] === $userId;
        }

        return $this->repository->isCalendarOwnedByUser($calendarId, $userId);
    }
}
