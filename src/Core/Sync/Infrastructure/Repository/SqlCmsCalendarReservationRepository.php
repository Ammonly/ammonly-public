<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Atomic transactional persistence adapter for CMS `#84 Calendar` slot reservations into Workspace,
 * eliminating conflict-check -> insert TOCTOU double-booking races via `GET_LOCK` + `FOR UPDATE`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsCalendarReservationRepository
{
    private const string SLOT_LOCK_PREFIX = 'ammonly_cal_slot_';

    public function __construct(
        private SqlCmsErpMirrorSyncRepository $mirrorRepo
    ) {
    }

    private static function cmsCalendarTable(): string
    {
        return AppTier::cms()->moduleTable('calendar_appointments');
    }

    private static function workspaceCalendarTable(): string
    {
        return AppTier::workspace()->moduleTable('calendar');
    }

    /** @return ?array<string, mixed> */
    public function findCmsAppointmentById(int $cmsAppointmentId): ?array
    {
        if ($cmsAppointmentId <= 0 || !$this->mirrorRepo->tableExists(self::cmsCalendarTable())) {
            return null;
        }
        $stmt = $this->mirrorRepo->getPdo()->prepare(
            'SELECT `id`, `c_uid`, `customer_id`, `company_id`, `order_id`, `service_id`, '
            . '`subject`, `description`, `start_date`, `end_date`, `status`, `hold_expires_at`, `special_access` '
            . 'FROM `' . self::cmsCalendarTable() . '` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $cmsAppointmentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function hasWorkspaceCalendarConflict(string $uid, string $startStr, string $endStr): bool
    {
        if (!$this->mirrorRepo->tableExists(self::workspaceCalendarTable())) {
            return false;
        }

        return $this->queryConflictLocked($this->mirrorRepo->getPdo(), $uid, $startStr, $endStr, false);
    }

    /**
     * Atomically verifies slot availability and upserts the Workspace calendar reservation inside a single
     * Workspace transaction serialized by a MariaDB `GET_LOCK` advisory lock + `FOR UPDATE` row lock.
     *
     * @param array<string, mixed> $appt
     * @return array{status: string, event_id: ?int}
     */
    public function reserveWorkspaceCalendarEventAtomic(array $appt, ?int $wsCompanyId): array
    {
        if (!$this->mirrorRepo->tableExists(self::workspaceCalendarTable())) {
            return ['status' => 'unavailable', 'event_id' => null];
        }

        $wsPdo = $this->mirrorRepo->getPdo();
        $isMysql = $this->isMysqlDriver($wsPdo);
        $lockKey = self::SLOT_LOCK_PREFIX . substr((string) ($appt['start_date'] ?? 'slot'), 0, 10);
        $lockAcquired = $isMysql && $this->acquireAdvisoryLock($wsPdo, $lockKey);
        if ($isMysql && !$lockAcquired) {
            return ['status' => 'conflict', 'event_id' => null];
        }

        try {
            return $this->executeReservationTransaction($wsPdo, $appt, $wsCompanyId, $isMysql);
        } finally {
            if ($lockAcquired) {
                $this->releaseAdvisoryLock($wsPdo, $lockKey);
            }
        }
    }

    /**
     * @param array<string, mixed> $appt
     * @return array{status: string, event_id: ?int}
     */
    private function executeReservationTransaction(
        PDO $wsPdo,
        array $appt,
        ?int $wsCompanyId,
        bool $isMysql
    ): array {
        $startedTx = !$wsPdo->inTransaction();
        if ($startedTx) {
            $wsPdo->beginTransaction();
        }
        try {
            $uid = (string) $appt['c_uid'];
            $startStr = (string) $appt['start_date'];
            $endStr = (string) $appt['end_date'];
            if ($this->queryConflictLocked($wsPdo, $uid, $startStr, $endStr, $isMysql)) {
                if ($startedTx && $wsPdo->inTransaction()) {
                    $wsPdo->rollBack();
                }

                return ['status' => 'conflict', 'event_id' => null];
            }

            $eventId = $this->upsertWorkspaceCalendarEvent($appt, $wsCompanyId);
            if ($startedTx && $wsPdo->inTransaction()) {
                $wsPdo->commit();
            }

            return ['status' => 'reserved', 'event_id' => $eventId];
        } catch (PDOException $e) {
            if ($startedTx && $wsPdo->inTransaction()) {
                $wsPdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $appt */
    public function upsertWorkspaceCalendarEvent(array $appt, ?int $wsCompanyId): int
    {
        if (!$this->mirrorRepo->tableExists(self::workspaceCalendarTable())) {
            return 0;
        }
        $wsPdo = $this->mirrorRepo->getPdo();
        $uid = (string) $appt['c_uid'];
        $cmsApptId = (int) ($appt['id'] ?? 0);
        $existingId = !empty($appt['workspace_event_id']) ? (int) $appt['workspace_event_id'] : 0;
        if ($existingId <= 0 && $cmsApptId > 0) {
            $existingId = (int) ($this->mirrorRepo->resolveMappedTargetId(
                'cms', 'cms_appointments', $cmsApptId, 'workspace', 'calendar'
            ) ?? 0);
        }
        if ($existingId <= 0) {
            $chk = $wsPdo->prepare(
                'SELECT `id` FROM `' . self::workspaceCalendarTable() . '` WHERE `c_uid` = :uid LIMIT 1'
            );
            $chk->execute([':uid' => $uid]);
            $existingId = (int) ($chk->fetchColumn() ?: 0);
        }
        $wsStatus = (string) ($appt['status'] ?? 'planned') === 'cancelled' ? 'cancelled' : 'planned';
        if ($existingId > 0) {
            $wsPdo->prepare(
                'UPDATE `' . self::workspaceCalendarTable() . '` SET `status` = :st, `start_date` = :sd, '
                . '`end_date` = :ed WHERE `id` = :id'
            )->execute([
                ':st' => $wsStatus,
                ':sd' => $appt['start_date'],
                ':ed' => $appt['end_date'],
                ':id' => $existingId,
            ]);

            return $existingId;
        }
        $wsPdo->prepare(
            'INSERT INTO `' . self::workspaceCalendarTable() . '` '
            . '(`c_uid`, `subject`, `start_date`, `end_date`, `event_type`, `status`, `company_id`, '
            . '`description`, `created_by`, `owner`, `special_access`) '
            . "VALUES (:uid, :subj, :sd, :ed, 'service_portal', :st, :cid, :dsc, 1, 1, 1)"
        )->execute([
            ':uid'  => $uid,
            ':subj' => (string) $appt['subject'],
            ':sd'   => (string) $appt['start_date'],
            ':ed'   => (string) $appt['end_date'],
            ':st'   => $wsStatus,
            ':cid'  => $wsCompanyId,
            ':dsc'  => (string) ($appt['description'] ?? ''),
        ]);

        return (int) $wsPdo->lastInsertId();
    }

    public function updateCmsAppointmentSyncState(int $cmsId, ?int $wsEventId, string $status): void
    {
        if ($wsEventId !== null && $wsEventId > 0 && $cmsId > 0) {
            $this->mirrorRepo->recordIdentityMapping('calendar', $wsEventId, 'cms_appointments', $cmsId);
        }
        if (!$this->mirrorRepo->tableExists(self::cmsCalendarTable())) {
            return;
        }
        $this->mirrorRepo->getPdo()->prepare(
            'UPDATE `' . self::cmsCalendarTable() . '` SET `status` = :st WHERE `id` = :id'
        )->execute([':st' => $status, ':id' => $cmsId]);
    }

    private function queryConflictLocked(
        PDO $wsPdo,
        string $uid,
        string $startStr,
        string $endStr,
        bool $forUpdate
    ): bool {
        $lockClause = $forUpdate ? ' FOR UPDATE' : '';
        $stmt = $wsPdo->prepare(
            'SELECT `id` FROM `' . self::workspaceCalendarTable() . '` '
            . "WHERE `event_type` = 'service_portal' AND `special_access` = 1 AND `status` <> 'cancelled' "
            . 'AND (`c_uid` IS NULL OR `c_uid` <> :uid) '
            . 'AND `start_date` < :end_dt AND `end_date` > :start_dt LIMIT 1' . $lockClause
        );
        $stmt->execute([':uid' => $uid, ':end_dt' => $endStr, ':start_dt' => $startStr]);

        return $stmt->fetchColumn() !== false;
    }

    private function isMysqlDriver(PDO $pdo): bool
    {
        return in_array((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME), ['mysql', 'mariadb'], true);
    }

    private function acquireAdvisoryLock(PDO $pdo, string $lockKey): bool
    {
        $stmt = $pdo->prepare('SELECT GET_LOCK(:lk, 5)');
        $stmt->execute([':lk' => $lockKey]);

        return (int) $stmt->fetchColumn() === 1;
    }

    private function releaseAdvisoryLock(PDO $pdo, string $lockKey): void
    {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:lk)');
        $stmt->execute([':lk' => $lockKey]);
    }
}
