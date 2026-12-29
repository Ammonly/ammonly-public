<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Dav\Domain\Repository\DavCalendarRecordRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation for owner-scoped CalDAV calendar event persistence.
 */
final readonly class SqlDavCalendarRecordRepository implements DavCalendarRecordRepositoryInterface
{
    private string $table;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->table = $prefix . 'mod_calendar_records';
    }

    public function isCalendarOwnedByUser(int $calendarId, int $userId): bool
    {
        if ($calendarId <= 0 || !SqlIdentifierValidator::isValid($this->table)) {
            return false;
        }

        try {
            $quoted = SqlIdentifierValidator::quote($this->table);
            $stmt = $this->pdo->prepare("SELECT `owner` FROM {$quoted} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $calendarId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) && (int) ($row['owner'] ?? 0) === $userId;
        } catch (PDOException $e) {
            error_log('[SqlDavCalendarRecordRepository] Ownership check failed: ' . $e->getMessage());
            return false;
        }
    }

    public function findOwnedCalendarRecord(int $calendarId, int $userId): ?array
    {
        if (!SqlIdentifierValidator::isValid($this->table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `subject`, `description`, `location`, `meeting_url`, `event_type`, `priority`, '
            . '`reminder_minutes`, `is_all_day`, `status`, `start_date`, `end_date`, `c_etag`, `c_uid`, '
            . "`sequence`, `c_isopaque`, `attendees` FROM {$quoted} "
            . "WHERE `id` = :id AND `owner` = :userId{$activeClause} LIMIT 1"
        );
        $stmt->execute([':id' => $calendarId, ':userId' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateCalendarSyncMetadata(
        int $calendarId,
        int $userId,
        string $uid,
        string $etag,
        int $sequence,
    ): void {
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `c_uid` = :uid, `c_etag` = :etag, `sequence` = :seq "
            . "WHERE `id` = :id AND `owner` = :userId{$activeClause}"
        );
        $stmt->execute([
            ':uid' => $uid,
            ':etag' => $etag,
            ':seq' => $sequence,
            ':id' => $calendarId,
            ':userId' => $userId,
        ]);
    }

    public function findExistingCalendarByUids(array $lookupUids, int $userId): ?array
    {
        if ($lookupUids === [] || !SqlIdentifierValidator::isValid($this->table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $uidPhs = [];
        $params = [':userId' => $userId];
        foreach ($lookupUids as $idx => $candidateUid) {
            $ph = ":uid{$idx}";
            $uidPhs[] = $ph;
            $params[$ph] = $candidateUid;
        }
        $inSql = implode(', ', $uidPhs);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `c_etag`, `c_uid` FROM {$quoted} "
            . "WHERE `c_uid` IN ({$inSql}) AND `owner` = :userId{$activeClause}"
        );
        $stmt->execute($params);

        $byUid = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byUid[(string) ($row['c_uid'] ?? '')] = $row;
        }
        foreach ($lookupUids as $candidateUid) {
            if (isset($byUid[$candidateUid])) {
                return $byUid[$candidateUid];
            }
        }

        return null;
    }

    public function updateCalendarFromRemote(int $calendarId, int $userId, array $data): void
    {
        $quoted = SqlIdentifierValidator::quote($this->table);
        $activeClause = $this->activeClause();
        $hasStatus = SqlTableSchemaHelper::hasColumn($this->pdo, $this->table, 'status');
        $statusSet = $hasStatus ? ', `status` = :status' : '';
        $sql = "UPDATE {$quoted} SET `subject` = :subject, `description` = :desc, `location` = :loc, "
            . '`meeting_url` = :murl, `event_type` = :etype, `priority` = :prio, '
            . '`reminder_minutes` = :rmins, `is_all_day` = :allday, `start_date` = :sdate, '
            . '`end_date` = :edate, `c_etag` = :etag, `sequence` = :seq, `c_isopaque` = :opaque, '
            . "`attendees` = :attendees{$statusSet} "
            . "WHERE `id` = :id AND `owner` = :userId{$activeClause}";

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
            ':id' => $calendarId,
            ':userId' => $userId,
        ];
        if ($hasStatus) {
            $params[':status'] = $data['status'] ?? 'planned';
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    public function insertCalendarFromRemote(int $userId, array $data): void
    {
        $quoted = SqlIdentifierValidator::quote($this->table);
        $hasStatus = SqlTableSchemaHelper::hasColumn($this->pdo, $this->table, 'status');
        $statusCol = $hasStatus ? ', `status`' : '';
        $statusVal = $hasStatus ? ', :status' : '';
        $sql = "INSERT INTO {$quoted} (`c_uid`, `c_etag`, `sequence`, `c_isopaque`, `is_all_day`, `subject`, "
            . '`description`, `location`, `meeting_url`, `event_type`, `priority`, `reminder_minutes`, '
            . "`start_date`, `end_date`, `attendees`, `created_by`, `owner`{$statusCol}) "
            . 'VALUES (:uid, :etag, :seq, :opaque, :allday, :subject, :desc, :loc, :murl, :etype, :prio, '
            . ":rmins, :sdate, :edate, :attendees, :c_by, :c_owner{$statusVal})";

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

    private function activeClause(): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $this->table, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
    }
}
