<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PrefixMetadata;
use DateTimeImmutable;
use PDO;

/**
 * Synchronizes rule-level and per-period series counters for periodic prefix rules without dynamic tags.
 *
 * Carries an active rule-level `current_number` over into `{prefix}core_prefix_series_counters` on first
 * periodic allocation (preserving already-advanced periods even when the first call lands in a new year/month)
 * and keeps the rule's `current_number` / `last_reset_date` preview mirror aligned for the latest period.
 *
 * Must execute while the prefix rule row is locked (`FOR UPDATE`) by the caller.
 */
final readonly class PrefixSeriesCounterSeeder
{
    private const string PERIOD_ALL = 'all';
    private const string SQL_SERIES_WHERE = 'WHERE `prefix_id` = :pid AND `series_key` = :skey '
        . 'AND `period_key` = :pkey';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    /**
     * Seeds the rule's active period counter from the locked `PrefixMetadata` row when not yet present.
     */
    public function seed(PrefixMetadata $meta, string $seriesKey, string $periodKey): void
    {
        if ($periodKey === self::PERIOD_ALL || $meta->currentNumber <= max(1, $meta->startNumber)) {
            return;
        }

        $targetPeriod = $this->resolveRulePeriod($meta->lastResetDate, $periodKey);
        if ($targetPeriod === '' && $meta->lastResetDate === null && $seriesKey === $periodKey) {
            $targetPeriod = $periodKey;
        }
        if (
            $targetPeriod === ''
            || ($seriesKey !== $periodKey && $seriesKey !== $targetPeriod)
            || $this->readSeriesCounter($meta->id, $targetPeriod, $targetPeriod) !== null
        ) {
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $this->seriesTable()
            . ' (`prefix_id`, `series_key`, `period_key`, `current_number`) VALUES (:pid, :skey, :pkey, :next)'
        );
        $stmt->execute([
            ':pid'  => $meta->id,
            ':skey' => $targetPeriod,
            ':pkey' => $targetPeriod,
            ':next' => $meta->currentNumber,
        ]);
    }

    /**
     * Keeps `core_prefix_records.current_number` synchronized for non-dynamic periodic rules on the latest period.
     */
    public function syncRulePreviewCounter(
        PrefixMetadata $meta,
        string $seriesKey,
        string $periodKey,
        int $nextNumber,
        DateTimeImmutable $now,
    ): void {
        if ($periodKey === self::PERIOD_ALL || $seriesKey !== $periodKey) {
            return;
        }
        $lastPeriod = $this->resolveRulePeriod($meta->lastResetDate, $periodKey);
        if ($lastPeriod !== '' && $lastPeriod > $periodKey) {
            return;
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_records');
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET `current_number` = :next, `last_reset_date` = :last, "
            . '`updated_at` = CURRENT_TIMESTAMP WHERE `id` = :id'
        );
        $stmt->execute([
            ':next' => $nextNumber,
            ':last' => $now->format('Y-m-d H:i:s'),
            ':id'   => $meta->id,
        ]);
    }

    private function resolveRulePeriod(?string $lastResetDate, string $referencePeriodKey): string
    {
        $trimmed = trim((string) ($lastResetDate ?? ''));
        $len = strlen($referencePeriodKey);
        if ($trimmed === '' || $len === 0 || strlen($trimmed) < $len) {
            return '';
        }
        $candidate = substr($trimmed, 0, $len);

        return preg_match('/^\d{4}(?:-\d{2}(?:-\d{2})?)?$/', $candidate) === 1 ? $candidate : '';
    }

    private function readSeriesCounter(int $prefixId, string $seriesKey, string $periodKey): ?int
    {
        $stmt = $this->pdo->prepare(
            'SELECT `current_number` FROM ' . $this->seriesTable() . ' ' . self::SQL_SERIES_WHERE . ' LIMIT 1'
        );
        $stmt->execute([':pid' => $prefixId, ':skey' => $seriesKey, ':pkey' => $periodKey]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (int) $value;
    }

    private function seriesTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'core_prefix_series_counters');
    }
}
