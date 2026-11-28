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
use App\Modules\Dav\Infrastructure\Converter\ICalendarConverter;
use Exception;
use PDO;
use PDOException;

/**
 * Calendar DAV Synchronization Application Service across tiers (p_, h_, c_, s_).
 *
 * Coordinates CalDAV push and pull operations with strict record-owner isolation.
 *
 * @package App\Modules\Dav\Application\Service
 */
final readonly class DavCalendarSyncService
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private DavClientInterface $davClient,
        private ICalendarConverter $converter,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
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

        $record = $this->findCalendarRecord($calendarId, $account->userId);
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

        $table = $this->tablePrefix . 'mod_calendar_records';
        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
        $activeClause = $this->activeClause($table);
        $sql = sprintf(
            'UPDATE %s SET `c_uid` = :uid, `c_etag` = :etag, `sequence` = :seq '
            . 'WHERE `id` = :id AND `owner` = :userId%s',
            $quotedTable,
            $activeClause
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':uid' => $uid,
            ':etag' => $newEtag,
            ':seq' => $sequence,
            ':id' => $calendarId,
            ':userId' => $account->userId,
        ]);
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
        $table = $this->tablePrefix . 'mod_calendar_records';

        try {
            $resources = $this->davClient->listResources($account, $account->getCalendarUrl(), 'calendar');
        } catch (Exception $e) {
            $result->addError('Failed to list CalDAV resources: ' . $e->getMessage());
            return $result;
        }

        foreach ($resources as $resource) {
            try {
                $this->syncRemoteResource($account, $resource, $table, $result);
            } catch (Exception $e) {
                $result->addError(sprintf('Error syncing event %s: %s', $resource->uid, $e->getMessage()));
            }
        }

        return $result;
    }

    private function syncRemoteResource(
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

        $internalUid = trim((string) ($mapped['c_uid'] ?? ''));
        $lookupUids = array_values(array_unique(array_filter([$internalUid, $resource->uid])));
        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
        $activeClause = $this->activeClause($table);
        $existing = false;
        foreach ($lookupUids as $candidateUid) {
            $stmt = $this->pdo->prepare(sprintf(
                'SELECT `id`, `c_etag` FROM %s WHERE `c_uid` = :uid AND `owner` = :userId%s LIMIT 1',
                $quotedTable,
                $activeClause
            ));
            $stmt->execute([':uid' => $candidateUid, ':userId' => $account->userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                $existing = $row;
                break;
            }
        }

        if ($existing !== false && (string) ($existing['c_etag'] ?? '') === $resource->etag) {
            $result->skippedCount++;
            return;
        }

        if ($existing !== false) {
            $this->updateCalendarRecord($table, (int) $existing['id'], $account->userId, $mapped);
            $result->updatedCount++;
        } else {
            $this->insertCalendarRecord($table, $account->userId, $mapped);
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
        if ($calendarId <= 0) {
            return false;
        }

        $isOwned = false;
        try {
            $table = $this->tablePrefix . 'mod_calendar_records';
            $stmt = $this->pdo->prepare(sprintf('SELECT `owner` FROM `%s` WHERE `id` = :id LIMIT 1', $table));
            $stmt->execute([':id' => $calendarId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $isOwned = is_array($row) && (int) ($row['owner'] ?? 0) === $userId;
        } catch (PDOException $e) {
            error_log('[DavCalendarSyncService] Ownership check failed: ' . $e->getMessage());
        }

        return $isOwned;
    }

    /** @return array<string, mixed>|null */
    private function findCalendarRecord(int $calendarId, int $userId): ?array
    {
        $table = $this->tablePrefix . 'mod_calendar_records';
        $activeClause = $this->activeClause($table);
        $stmt = $this->pdo->prepare(sprintf(
            'SELECT `id`, `subject`, `description`, `location`, `meeting_url`, `event_type`, `priority`, '
            . '`reminder_minutes`, `is_all_day`, `status`, `start_date`, `end_date`, `c_etag`, `c_uid`, '
            . '`sequence`, `c_isopaque`, `attendees` FROM `%s` '
            . 'WHERE `id` = :id AND `owner` = :userId%s LIMIT 1',
            $table,
            $activeClause
        ));
        $stmt->execute([':id' => $calendarId, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $data */
    private function updateCalendarRecord(string $table, int $id, int $userId, array $data): void
    {
        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
        $activeClause = $this->activeClause($table);
        $hasStatus = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'status');
        $statusSet = $hasStatus ? ', `status` = :status' : '';
        $sql = sprintf(
            'UPDATE %s SET `subject` = :subject, `description` = :desc, `location` = :loc, '
            . '`meeting_url` = :murl, `event_type` = :etype, `priority` = :prio, '
            . '`reminder_minutes` = :rmins, `is_all_day` = :allday, `start_date` = :sdate, '
            . '`end_date` = :edate, `c_etag` = :etag, `sequence` = :seq, `c_isopaque` = :opaque, '
            . '`attendees` = :attendees%s '
            . 'WHERE `id` = :id AND `owner` = :userId%s',
            $quotedTable,
            $statusSet,
            $activeClause
        );
        $params = [
            ':subject' => $data['subject'] ?? '',
            ':desc' => $data['description'] ?? '',
            ':loc' => $data['location'] ?? '',
            ':murl' => $data['meeting_url'] ?? '',
            ':etype' => $data['event_type'] ?? 'meeting',
            ':prio' => $data['priority'] ?? 'normal',
            ':rmins' => $data['reminder_minutes'] ?? 15,
            ':allday' => $data['is_all_day'] ?? 0,
            ':sdate' => $data['start_date'] ?? null,
            ':edate' => $data['end_date'] ?? null,
            ':etag' => $data['c_etag'] ?? '',
            ':seq' => $data['sequence'] ?? 0,
            ':opaque' => $data['c_isopaque'] ?? 1,
            ':attendees' => $data['attendees'] ?? null,
            ':id' => $id,
            ':userId' => $userId,
        ];
        if ($hasStatus) {
            $params[':status'] = $data['status'] ?? 'planned';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /** @param array<string, mixed> $data */
    private function insertCalendarRecord(string $table, int $userId, array $data): void
    {
        $quotedTable = \App\Core\Database\Security\SqlIdentifierValidator::quote($table);
        $hasStatus = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'status');
        $statusCol = $hasStatus ? ', `status`' : '';
        $statusVal = $hasStatus ? ', :status' : '';
        $sql = sprintf(
            'INSERT INTO %s (`c_uid`, `c_etag`, `sequence`, `c_isopaque`, `is_all_day`, `subject`, '
            . '`description`, `location`, `meeting_url`, `event_type`, `priority`, `reminder_minutes`, '
            . '`start_date`, `end_date`, `attendees`, `created_by`, `owner`%s) '
            . 'VALUES (:uid, :etag, :seq, :opaque, :allday, :subject, :desc, :loc, :murl, :etype, :prio, '
            . ':rmins, :sdate, :edate, :attendees, :c_by, :c_owner%s)',
            $quotedTable,
            $statusCol,
            $statusVal
        );
        $params = [
            ':uid' => $data['c_uid'],
            ':etag' => $data['c_etag'],
            ':seq' => $data['sequence'] ?? 0,
            ':opaque' => $data['c_isopaque'] ?? 1,
            ':allday' => $data['is_all_day'] ?? 0,
            ':subject' => $data['subject'],
            ':desc' => $data['description'] ?? '',
            ':loc' => $data['location'] ?? '',
            ':murl' => $data['meeting_url'] ?? '',
            ':etype' => $data['event_type'] ?? 'meeting',
            ':prio' => $data['priority'] ?? 'normal',
            ':rmins' => $data['reminder_minutes'] ?? 15,
            ':sdate' => $data['start_date'],
            ':edate' => $data['end_date'],
            ':attendees' => $data['attendees'] ?? null,
            ':c_by' => $userId,
            ':c_owner' => $userId,
        ];
        if ($hasStatus) {
            $params[':status'] = $data['status'] ?? 'planned';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function activeClause(string $table): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access') ? ' AND `special_access` = 1' : '';
    }
}
