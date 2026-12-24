<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Exception\PrefixNotFoundException;
use App\Core\Engine\Domain\Model\PrefixMetadata;
use App\Core\Engine\Domain\Repository\SeriesAwarePrefixRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * SQL Implementation of Prefix Repository.
 *
 * Handles querying prefix rules, executing concurrency-safe sequence increments
 * with row-level locks, isolated sub-series counters, and picklist short codes.
 */
final readonly class SqlPrefixRepository implements SeriesAwarePrefixRepositoryInterface
{
    private const string PREFIX_COLUMNS = 'id, module_id, field_id, name, prefix, postfix, '
        . 'pattern, leading_zeros, start_number, current_number, step, reset_frequency, '
        . 'last_reset_date, picklist_field_id, is_active, description';
    private const string SQL_FOR_UPDATE = ' FOR UPDATE';
    private const string SQL_WHERE_ID = 'WHERE id = :id';

    private string $tablePrefix;

    /**
     * SqlPrefixRepository constructor.
     *
     * @param PDO         $pdo         Database connection.
     * @param string|null $tablePrefix Database table prefix (`p_`, `h_`, `c_`, or `s_`).
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix((string) ($prefix))) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $prefix)
            );
        }
        $this->tablePrefix = $prefix;
    }

    private function selectPrefixBase(): string
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_records');

        return 'SELECT ' . self::PREFIX_COLUMNS . " FROM {$table} ";
    }

    /** {@inheritdoc} */
    public function findActiveByModule(int $moduleId): array
    {
        $sql = $this->selectPrefixBase()
            . 'WHERE module_id = :module_id AND is_active = 1 '
            . 'ORDER BY id ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module_id' => $moduleId]);

        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $results[] = PrefixMetadata::fromArray($row);
        }

        return $results;
    }

    /** {@inheritdoc} */
    public function findByModuleAndField(int $moduleId, int $fieldId): ?PrefixMetadata
    {
        $sql = $this->selectPrefixBase()
            . 'WHERE module_id = :module_id AND field_id = :field_id AND is_active = 1 '
            . 'LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':module_id' => $moduleId,
            ':field_id'  => $fieldId,
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return PrefixMetadata::fromArray($row);
    }

    /** {@inheritdoc} */
    public function acquireNextNumber(int $prefixId, DateTimeImmutable $now): int
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $forUpdate = $isSqlite ? '' : self::SQL_FOR_UPDATE;

            // Lock the prefix configuration row for atomic update
            $selectSql = $this->selectPrefixBase()
                . self::SQL_WHERE_ID . $forUpdate;

            $selectStmt = $this->pdo->prepare($selectSql);
            $selectStmt->execute([':id' => $prefixId]);
            $row = $selectStmt->fetch(PDO::FETCH_ASSOC);

            if ($row === false) {
                throw PrefixNotFoundException::forId($prefixId);
            }

            $meta = PrefixMetadata::fromArray($row);

            $allocatedNumber = $meta->currentNumber;
            $step = max(1, $meta->step);

            if ($meta->shouldReset($now)) {
                $allocatedNumber = $meta->startNumber;
            } elseif ($allocatedNumber <= 1 && $meta->startNumber <= 1) {
                $maxExistingId = $this->resolveMaxExistingIdForModule($meta->moduleId);
                if ($maxExistingId >= $allocatedNumber) {
                    $allocatedNumber = $maxExistingId + 1;
                }
            }

            $nextNumber = $allocatedNumber + $step;
            $nowFormatted = $now->format('Y-m-d H:i:s');

            $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_records');
            $updateSql = "UPDATE {$table} "
                . 'SET current_number = :next_number, last_reset_date = :last_reset_date, '
                . 'updated_at = CURRENT_TIMESTAMP '
                . self::SQL_WHERE_ID;

            $updateStmt = $this->pdo->prepare($updateSql);
            $updateStmt->execute([
                ':next_number'      => $nextNumber,
                ':last_reset_date'  => $nowFormatted,
                ':id'               => $prefixId,
            ]);

            if ($ownsTransaction) {
                $this->pdo->commit();
            }

            return $allocatedNumber;
        } catch (\Exception $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function findPicklistShortCode(int|string $valueOrId, int $picklistId): ?string
    {
        $isNumeric = is_numeric($valueOrId);
        $where = $isNumeric
            ? '(id = :val_id OR value = :val_str)'
            : 'value = :val_str';

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_value_records');
        $sql = 'SELECT short_code, value '
            . "FROM {$table} "
            . "WHERE picklist_id = :picklist_id AND {$where} "
            . 'LIMIT 1';

        $params = [
            ':picklist_id' => $picklistId,
            ':val_str'     => (string) $valueOrId,
        ];
        if ($isNumeric) {
            $params[':val_id'] = (int) $valueOrId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        $shortCode = trim((string) ($row['short_code'] ?? ''));
        if ($shortCode !== '') {
            return $shortCode;
        }

        return trim((string) ($row['value'] ?? ''));
    }

    private function resolveMaxExistingIdForModule(int $moduleId): int
    {
        try {
            $modTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
            $modStmt = $this->pdo->prepare("SELECT `table_name` FROM {$modTable} WHERE `id` = :mid LIMIT 1");
            $modStmt->execute([':mid' => $moduleId]);
            $tableName = trim((string) ($modStmt->fetchColumn() ?: ''));
            if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
                return 0;
            }
            $quotedTarget = SqlIdentifierValidator::quote($tableName);
            $maxStmt = $this->pdo->query("SELECT COALESCE(MAX(`id`), 0) FROM {$quotedTarget}");
            return $maxStmt !== false ? (int) $maxStmt->fetchColumn() : 0;
        } catch (\PDOException) {
            return 0;
        }
    }

    /** {@inheritdoc} */
    public function acquireNextSeriesNumber(int $prefixId, string $seriesKey, DateTimeImmutable $now): int
    {
        $cleanSeries = trim($seriesKey);
        if ($cleanSeries === '' || !$this->seriesCountersTableExists()) {
            return $this->acquireNextNumber($prefixId, $now);
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $meta = $this->loadLockedPrefixRule($prefixId);
            $periodKey = $this->resolveSeriesPeriodKey($meta->resetFrequency, $now);
            $seeder = new PrefixSeriesCounterSeeder($this->pdo, $this->tablePrefix);
            $seeder->seed($meta, $cleanSeries, $periodKey);
            $allocated = $this->incrementSeriesCounterRow($prefixId, $cleanSeries, $periodKey, $meta);
            $seeder->syncRulePreviewCounter(
                $meta,
                $cleanSeries,
                $periodKey,
                $allocated + max(1, $meta->step),
                $now
            );

            if ($ownsTransaction) {
                $this->pdo->commit();
            }

            return $allocated;
        } catch (\Exception $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function loadLockedPrefixRule(int $prefixId): PrefixMetadata
    {
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $forUpdate = $isSqlite ? '' : self::SQL_FOR_UPDATE;
        $stmt = $this->pdo->prepare($this->selectPrefixBase() . self::SQL_WHERE_ID . $forUpdate);
        $stmt->execute([':id' => $prefixId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw PrefixNotFoundException::forId($prefixId);
        }

        return PrefixMetadata::fromArray($row);
    }

    private function resolveSeriesPeriodKey(string $resetFrequency, DateTimeImmutable $now): string
    {
        return match (strtolower(trim($resetFrequency))) {
            'yearly', 'annual' => $now->format('Y'),
            'monthly'          => $now->format('Y-m'),
            'daily'            => $now->format('Y-m-d'),
            default            => 'all',
        };
    }

    private function incrementSeriesCounterRow(
        int $prefixId,
        string $seriesKey,
        string $periodKey,
        PrefixMetadata $meta
    ): int {
        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_series_counters');
        $start = max(1, $meta->startNumber);
        $step = max(1, $meta->step);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return $this->incrementSeriesCounterSqlite($quotedTable, $prefixId, $seriesKey, $periodKey, $start, $step);
        }

        $sql = "INSERT INTO {$quotedTable} (`prefix_id`, `series_key`, `period_key`, `current_number`) "
            . 'VALUES (:pid, :skey, :pkey, :initial_next) '
            . 'ON DUPLICATE KEY UPDATE `current_number` = LAST_INSERT_ID(`current_number` + :step)';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':pid'          => $prefixId,
            ':skey'         => $seriesKey,
            ':pkey'         => $periodKey,
            ':initial_next' => $start + $step,
            ':step'         => $step,
        ]);

        if ($stmt->rowCount() === 1) {
            return $start;
        }

        return max($start, (int) $this->pdo->lastInsertId() - $step);
    }

    private function incrementSeriesCounterSqlite(
        string $quotedTable,
        int $prefixId,
        string $seriesKey,
        string $periodKey,
        int $start,
        int $step
    ): int {
        $sel = $this->pdo->prepare(
            "SELECT `id`, `current_number` FROM {$quotedTable} "
            . 'WHERE `prefix_id` = :pid AND `series_key` = :skey AND `period_key` = :pkey LIMIT 1'
        );
        $sel->execute([':pid' => $prefixId, ':skey' => $seriesKey, ':pkey' => $periodKey]);
        $existing = $sel->fetch(PDO::FETCH_ASSOC);

        if ($existing === false) {
            $ins = $this->pdo->prepare(
                "INSERT INTO {$quotedTable} (`prefix_id`, `series_key`, `period_key`, `current_number`) "
                . 'VALUES (:pid, :skey, :pkey, :next)'
            );
            $ins->execute([
                ':pid'  => $prefixId,
                ':skey' => $seriesKey,
                ':pkey' => $periodKey,
                ':next' => $start + $step,
            ]);

            return $start;
        }

        $allocated = (int) $existing['current_number'];
        $upd = $this->pdo->prepare("UPDATE {$quotedTable} SET `current_number` = :next WHERE `id` = :id");
        $upd->execute([':next' => $allocated + $step, ':id' => (int) $existing['id']]);

        return $allocated;
    }

    private function seriesCountersTableExists(): bool
    {
        $table = $this->tablePrefix . 'core_prefix_series_counters';
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $stmt->fetchColumn() !== false;
    }
}
