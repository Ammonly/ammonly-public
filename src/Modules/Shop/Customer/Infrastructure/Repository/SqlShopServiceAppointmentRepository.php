<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * PDO repository handling atomic advisory-locked service appointment slot checks,
 * booking persistence, cancellations, and upcoming schedule queries.
 */
final readonly class SqlShopServiceAppointmentRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public function isCalendarTableAvailable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->calendarTable()) !== [];
    }

    public function hasAppointmentConflict(string $startStr, string $endStr): bool
    {
        return $this->hasConflictingAppointmentSlot($startStr, $endStr, '');
    }

    /** @param array<string, mixed> $params */
    public function insertServiceAppointment(array $params): int
    {
        $this->pdo->prepare(
            'INSERT INTO `' . $this->calendarTable() . '` (`c_uid`, `customer_id`, `company_id`, `crm_company_id`, '
            . '`order_id`, `service_id`, `subject`, `description`, `start_date`, `end_date`, `status`, '
            . '`hold_expires_at`, `special_access`) '
            . 'VALUES (:uid, :cust, :scid, :ccid, :oid, :sid, :subj, :desc, :st, :en, :status, :hold, 1)'
        )->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $params */
    public function bookServiceAppointmentAtomic(string $startStr, string $endStr, array $params): ?int
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $isMysql = $driver === 'mysql';
        if (!$this->acquireAppointmentSlotLock($isMysql)) {
            return null;
        }
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($this->hasConflictingAppointmentSlot($startStr, $endStr, $driver === 'sqlite' ? '' : ' FOR UPDATE')) {
                if ($ownTx) {
                    $this->pdo->rollBack();
                }
                return null;
            }
            $id = $this->insertServiceAppointment($params);
            if ($ownTx) {
                $this->pdo->commit();
            }

            return $id;
        } catch (PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $this->releaseAppointmentSlotLock($isMysql);
        }
    }

    public function cancelServiceAppointment(int $appointmentId): void
    {
        $this->pdo->prepare(
            'UPDATE `' . $this->calendarTable() . "` SET `status` = 'cancelled' WHERE `id` = :id"
        )->execute([':id' => $appointmentId]);
    }

    /** @return list<array<string, mixed>> */
    public function fetchUpcomingAppointments(int $customerId): array
    {
        if ($customerId <= 0 || !$this->isCalendarTableAvailable()) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_event_id`, `subject`, `start_date`, `end_date`, `status` '
            . 'FROM `' . $this->calendarTable() . '` '
            . "WHERE `customer_id` = :cid AND `status` <> 'cancelled' AND `special_access` = 1 "
            . 'ORDER BY `start_date` ASC LIMIT 20'
        );
        $stmt->execute([':cid' => $customerId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countActiveFutureAppointments(int $customerId, string $nowStr): int
    {
        if ($customerId <= 0 || !$this->isCalendarTableAvailable()) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM `' . $this->calendarTable() . '` '
            . "WHERE `customer_id` = :cid AND `status` <> 'cancelled' AND `special_access` = 1 "
            . 'AND `end_date` >= :now_dt'
        );
        $stmt->execute([':cid' => $customerId, ':now_dt' => $nowStr]);

        return (int) $stmt->fetchColumn();
    }

    private function acquireAppointmentSlotLock(bool $isMysql): bool
    {
        if (!$isMysql) {
            return true;
        }
        $lockStmt = $this->pdo->query("SELECT GET_LOCK('ammonly_shop_appt_slot', 5)");

        return $lockStmt !== false && (int) $lockStmt->fetchColumn() === 1;
    }

    private function releaseAppointmentSlotLock(bool $isMysql): void
    {
        if (!$isMysql) {
            return;
        }
        try {
            $this->pdo->query("DO RELEASE_LOCK('ammonly_shop_appt_slot')");
        } catch (PDOException $e) {
            error_log('[SqlShopServiceAppointmentRepository] release lock error: ' . $e->getMessage());
        }
    }

    private function hasConflictingAppointmentSlot(string $startStr, string $endStr, string $forUpdate): bool
    {
        $capacity = max(1, min(100, (int) RuntimeSettingResolver::getFloat(
            'shop.appointments_slot_capacity',
            $this->pdo,
            $this->tablePrefix,
            1.0
        )));
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . $this->calendarTable() . '` '
            . "WHERE `special_access` = 1 AND `status` <> 'cancelled' "
            . "AND (`status` <> 'hold' OR `hold_expires_at` IS NULL OR `hold_expires_at` > :now) "
            . 'AND `start_date` < :end_dt AND `end_date` > :start_dt LIMIT ' . $capacity . $forUpdate
        );
        $stmt->execute([
            ':now'      => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ':end_dt'   => $endStr,
            ':start_dt' => $startStr,
        ]);

        return count($stmt->fetchAll(PDO::FETCH_COLUMN)) >= $capacity;
    }

    private function calendarTable(): string
    {
        return $this->tablePrefix . 'mod_calendar_appointments_records';
    }
}
