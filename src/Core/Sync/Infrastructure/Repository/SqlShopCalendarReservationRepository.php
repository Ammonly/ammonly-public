<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Atomic transactional persistence adapter for Shop `#84 Calendar` slot reservations into CRM,
 * eliminating conflict-check -> insert TOCTOU double-booking races via `GET_LOCK` + `FOR UPDATE`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopCalendarReservationRepository
{
    private const string SLOT_LOCK_PREFIX = 'ammonly_cal_slot_';

    public function __construct(
        private SqlShopErpMirrorSyncRepository $mirrorRepo
    ) {
    }

    private static function shopCalendarTable(): string
    {
        return AppTier::shop()->moduleTable('calendar_appointments');
    }

    private static function crmCalendarTable(): string
    {
        return AppTier::crm()->moduleTable('calendar');
    }

    /** @return ?array<string, mixed> */
    public function findShopAppointmentById(int $shopAppointmentId): ?array
    {
        if ($shopAppointmentId <= 0 || !$this->mirrorRepo->tableExists(self::shopCalendarTable())) {
            return null;
        }
        $stmt = $this->mirrorRepo->getPool()->shop()->prepare(
            'SELECT `id`, `crm_event_id`, `c_uid`, `customer_id`, `company_id`, `crm_company_id`, '
            . '`order_id`, `service_id`, `subject`, `description`, `start_date`, `end_date`, '
            . '`status`, `hold_expires_at`, `special_access` '
            . 'FROM `' . self::shopCalendarTable() . '` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $shopAppointmentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function hasCrmCalendarConflict(string $uid, string $startStr, string $endStr): bool
    {
        if (!$this->mirrorRepo->tableExists(self::crmCalendarTable())) {
            return false;
        }

        return $this->queryConflictLocked($this->mirrorRepo->getPool()->crm(), $uid, $startStr, $endStr, false);
    }

    /**
     * Atomically verifies slot availability and upserts the CRM calendar reservation inside a single
     * CRM transaction serialized by a MariaDB `GET_LOCK` advisory lock + `FOR UPDATE` row lock.
     *
     * @param array<string, mixed> $appt
     * @return array{status: string, event_id: ?int}
     */
    public function reserveCrmCalendarEventAtomic(array $appt, ?int $crmCompanyId): array
    {
        if (!$this->mirrorRepo->tableExists(self::crmCalendarTable())) {
            return ['status' => 'unavailable', 'event_id' => null];
        }

        $crmPdo = $this->mirrorRepo->getPool()->crm();
        $isMysql = $this->isMysqlDriver($crmPdo);
        $lockKey = self::SLOT_LOCK_PREFIX . substr((string) ($appt['start_date'] ?? 'slot'), 0, 10);
        $lockAcquired = $isMysql && $this->acquireAdvisoryLock($crmPdo, $lockKey);
        if ($isMysql && !$lockAcquired) {
            return ['status' => 'conflict', 'event_id' => null];
        }

        try {
            return $this->executeReservationTransaction($crmPdo, $appt, $crmCompanyId, $isMysql);
        } finally {
            if ($lockAcquired) {
                $this->releaseAdvisoryLock($crmPdo, $lockKey);
            }
        }
    }

    /**
     * @param array<string, mixed> $appt
     * @return array{status: string, event_id: ?int}
     */
    private function executeReservationTransaction(
        PDO $crmPdo,
        array $appt,
        ?int $crmCompanyId,
        bool $isMysql
    ): array {
        $startedTx = !$crmPdo->inTransaction();
        if ($startedTx) {
            $crmPdo->beginTransaction();
        }
        try {
            $uid = (string) $appt['c_uid'];
            $startStr = (string) $appt['start_date'];
            $endStr = (string) $appt['end_date'];
            if ($this->queryConflictLocked($crmPdo, $uid, $startStr, $endStr, $isMysql)) {
                if ($startedTx && $crmPdo->inTransaction()) {
                    $crmPdo->rollBack();
                }
                return ['status' => 'conflict', 'event_id' => null];
            }

            $eventId = $this->upsertCrmCalendarEvent($appt, $crmCompanyId);
            if ($startedTx && $crmPdo->inTransaction()) {
                $crmPdo->commit();
            }

            return ['status' => 'reserved', 'event_id' => $eventId];
        } catch (PDOException $e) {
            if ($startedTx && $crmPdo->inTransaction()) {
                $crmPdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $appt */
    public function upsertCrmCalendarEvent(array $appt, ?int $crmCompanyId): int
    {
        if (!$this->mirrorRepo->tableExists(self::crmCalendarTable())) {
            return 0;
        }
        $crmPdo = $this->mirrorRepo->getPool()->crm();
        $uid = (string) $appt['c_uid'];
        $existingId = !empty($appt['crm_event_id']) ? (int) $appt['crm_event_id'] : 0;
        if ($existingId <= 0) {
            $chk = $crmPdo->prepare('SELECT `id` FROM `' . self::crmCalendarTable() . '` WHERE `c_uid` = :uid LIMIT 1');
            $chk->execute([':uid' => $uid]);
            $existingId = (int) ($chk->fetchColumn() ?: 0);
        }
        $crmStatus = (string) ($appt['status'] ?? 'planned') === 'cancelled' ? 'cancelled' : 'planned';
        if ($existingId > 0) {
            $crmPdo->prepare(
                'UPDATE `' . self::crmCalendarTable() . '` SET `status` = :st, `start_date` = :sd, `end_date` = :ed '
                . 'WHERE `id` = :id'
            )->execute([
                ':st' => $crmStatus,
                ':sd' => $appt['start_date'],
                ':ed' => $appt['end_date'],
                ':id' => $existingId,
            ]);

            return $existingId;
        }
        $crmPdo->prepare(
            'INSERT INTO `' . self::crmCalendarTable() . '` '
            . '(`c_uid`, `subject`, `start_date`, `end_date`, `event_type`, `status`, `company_id`, '
            . '`description`, `created_by`, `owner`, `special_access`) '
            . "VALUES (:uid, :subj, :sd, :ed, 'service_portal', :st, :cid, :dsc, 1, 1, 1)"
        )->execute([
            ':uid'  => $uid,
            ':subj' => (string) $appt['subject'],
            ':sd'   => (string) $appt['start_date'],
            ':ed'   => (string) $appt['end_date'],
            ':st'   => $crmStatus,
            ':cid'  => $crmCompanyId,
            ':dsc'  => (string) ($appt['description'] ?? ''),
        ]);

        return (int) $crmPdo->lastInsertId();
    }

    public function updateShopAppointmentSyncState(int $shopId, ?int $crmEventId, string $status): void
    {
        if (!$this->mirrorRepo->tableExists(self::shopCalendarTable())) {
            return;
        }
        $this->mirrorRepo->getPool()->shop()->prepare(
            'UPDATE `' . self::shopCalendarTable() . '` SET `crm_event_id` = COALESCE(:cid, `crm_event_id`), '
            . '`status` = :st WHERE `id` = :id'
        )->execute([':cid' => $crmEventId, ':st' => $status, ':id' => $shopId]);
    }

    private function queryConflictLocked(
        PDO $crmPdo,
        string $uid,
        string $startStr,
        string $endStr,
        bool $forUpdate
    ): bool {
        $lockClause = $forUpdate ? ' FOR UPDATE' : '';
        $stmt = $crmPdo->prepare(
            'SELECT `id` FROM `' . self::crmCalendarTable() . '` '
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
