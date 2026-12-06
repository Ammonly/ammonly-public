<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlRelationCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use PDO;
use PDOException;

/**
 * Infrastructure SQL repository backing `WorkflowProcessCadenceActionHandler`
 * (`assign_round_robin` workload counting/assignment and `cadence_step` reply/queue/calendar SQL)
 * strictly within the active tier (`{$prefix}`).
 *
 * @package App\Modules\Automation\Infrastructure\Repository
 */
final readonly class SqlWorkflowProcessCadenceRepository
{
    private const string SQL_AND = ' AND ';
    private const string SQL_ACTIVE_ACCESS = '`special_access` = 1';
    private const string DT_FMT = 'Y-m-d H:i:s';

    private string $defaultPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = $this->resolvePrefix($defaultPrefix, false);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<int>
     */
    public function fetchCandidateUserIds(?string $prefix, array $params): array
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $usrTable = $this->resolveUsersTable($resolvedPrefix);
        if ($this->pdo === null || $usrTable === null) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $usrTable);
        $where = [
            self::SQL_ACTIVE_ACCESS,
            "`username` NOT IN ('system', 'sync')",
        ];
        if (isset($cols['is_system'])) {
            $where[] = '`is_system` = 0';
        }
        $bind = [];
        if (!empty($params['profile_id']) && isset($cols['profile_id'])) {
            $where[] = '`profile_id` = :pid';
            $bind[':pid'] = (int) $params['profile_id'];
        }
        if (!empty($params['structure_id']) && isset($cols['structure_id'])) {
            $where[] = '`structure_id` = :sid';
            $bind[':sid'] = (int) $params['structure_id'];
        }
        $explicitIds = $this->extractExplicitCandidateIds($params['candidate_user_ids'] ?? null);
        $sql = 'SELECT `id` FROM ' . SqlIdentifierValidator::quote($usrTable)
             . ' WHERE ' . implode(self::SQL_AND, $where) . ' ORDER BY `id` ASC LIMIT 100';

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute($bind);
                $ids = array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));

                return $explicitIds !== [] ? array_values(array_intersect($ids, $explicitIds)) : $ids;
            }
        } catch (PDOException $e) {
            error_log('[SqlWorkflowProcessCadenceRepository::fetchCandidateUserIds] ' . $e->getMessage());
        }

        return [];
    }

    /**
     * @param list<int> $candidates
     */
    public function pickLeastLoadedUser(string $mod, string $recTable, array $candidates, ?string $prefix = null): int
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $recTable) : [];
        if (!isset($cols['owner'])) {
            return $candidates[0];
        }

        $counts = array_fill_keys($candidates, 0);
        [$stageCol, $terminalVals] = $this->resolveTerminalStageValues($mod, $cols, $resolvedPrefix);
        $ph = implode(', ', array_fill(0, count($candidates), '?'));
        $bind = array_values($candidates);
        $sql = 'SELECT `owner`, COUNT(*) AS `cnt` FROM ' . SqlIdentifierValidator::quote($recTable)
             . " WHERE `owner` IN ({$ph})"
             . (isset($cols['special_access']) ? self::SQL_AND . self::SQL_ACTIVE_ACCESS : '');
        if ($stageCol !== null && $terminalVals !== []) {
            $tPh = implode(', ', array_fill(0, count($terminalVals), '?'));
            $sql .= self::SQL_AND . SqlIdentifierValidator::quote($stageCol) . " NOT IN ({$tPh})";
            array_push($bind, ...$terminalVals);
        }
        $this->populateWorkloadCounts($sql . ' GROUP BY `owner`', $bind, $counts);
        asort($counts);

        return (int) array_key_first($counts);
    }

    public function persistOwnerAssignment(string $recTable, int $recId, int $userId): void
    {
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $recTable) === []) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE ' . SqlIdentifierValidator::quote($recTable) . ' SET `owner` = :u WHERE `id` = :id'
            );
            if ($stmt !== false) {
                $stmt->execute([':u' => $userId, ':id' => $recId]);
            }
        } catch (PDOException $e) {
            error_log('[SqlWorkflowProcessCadenceRepository::persistOwnerAssignment] ' . $e->getMessage());
        }
    }

    public function hasInboundReplySince(?string $prefix, string $mod, int $recId, string $since): bool
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $mailTable = $resolvedPrefix . 'mod_emails_records';
        $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $mailTable) : [];
        $fk = SqlRelationCatalogReader::resolveRelation1mParentFk($this->pdo, $resolvedPrefix, $mod, 'emails')
            ?? SqlRelationCatalogReader::resolveRelation1mParentFk($this->pdo, $resolvedPrefix, $mod, 'webmail')
            ?? (str_ends_with($mod, 'ies') ? substr($mod, 0, -3) . 'y_id' : rtrim($mod, 's') . '_id');
        if ($this->pdo === null || !isset($cols[$fk], $cols['direction'])) {
            return false;
        }
        $dateCol = isset($cols['received_at']) ? 'received_at' : 'created_at';
        $sinceClause = ($since !== '' && isset($cols[$dateCol]))
            ? self::SQL_AND . SqlIdentifierValidator::quote($dateCol) . ' >= :s'
            : '';
        $saClause = isset($cols['special_access']) ? self::SQL_AND . self::SQL_ACTIVE_ACCESS : '';
        $sql = 'SELECT 1 FROM ' . SqlIdentifierValidator::quote($mailTable)
             . ' WHERE ' . SqlIdentifierValidator::quote($fk) . " = :rid AND `direction` = 'inbound'"
             . $saClause . $sinceClause . ' LIMIT 1';
        $bind = $sinceClause !== '' ? [':rid' => $recId, ':s' => $since] : [':rid' => $recId];

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute($bind);

                return $stmt->fetchColumn() !== false;
            }
        } catch (PDOException $e) {
            error_log('[SqlWorkflowProcessCadenceRepository::hasInboundReplySince] ' . $e->getMessage());
        }

        return false;
    }

    public function enqueueCadenceQueueStep(
        ?string $prefix,
        string $mod,
        int $recId,
        string $subject,
        string $scheduledAt,
        int $owner,
        string $channel = 'call',
    ): void {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $qTable = $this->resolveQueueTable($resolvedPrefix);
        $cols = ($qTable !== null && $this->pdo !== null)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $qTable)
            : [];
        if ($qTable === null || !isset($cols['status'], $cols['payload'])) {
            return;
        }
        $payload = (string) json_encode([
            'cadence_ref' => "{$mod}:{$recId}", 'module' => $mod, 'record_id' => $recId,
            'subject' => $subject, 'channel' => $channel, 'scheduled_at' => $scheduledAt,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $actor = max(1, $owner);
        $row = [
            'job_type' => 'workflow_cadence_step', 'label' => $subject, 'status' => 'pending',
            'payload' => $payload, 'cadence_ref' => "{$mod}:{$recId}", 'progress_percent' => 0,
            'total_items' => 1, 'processed_items' => 0, 'attempts' => 0, 'max_attempts' => 3,
            'created_by' => $actor, 'owner' => $actor,
        ];

        $this->executeSchemaInsert($qTable, $cols, $row, 'enqueueCadenceQueueStep');
    }

    public function cancelPendingQueueSteps(?string $prefix, string $mod, int $recId): void
    {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $qTable = $this->resolveQueueTable($resolvedPrefix);
        $cols = ($qTable !== null && $this->pdo !== null)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $qTable)
            : [];
        if ($this->pdo === null || $qTable === null || !isset($cols['status'], $cols['payload'])) {
            return;
        }
        $cadenceRef = "{$mod}:{$recId}";
        if (isset($cols['cadence_ref'])) {
            $matchExpr = '`cadence_ref` = :cref';
            $bind = [':cref' => $cadenceRef];
        } else {
            $matchExpr = '(`payload` LIKE :pat1 OR `payload` LIKE :pat2)';
            $bind = [
                ':pat1' => '%"cadence_ref":"' . $cadenceRef . '"%',
                ':pat2' => '%"cadence_ref": "' . $cadenceRef . '"%',
            ];
        }

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE ' . SqlIdentifierValidator::quote($qTable)
                . " SET `status` = 'cancelled' WHERE `status` IN ('pending', 'queued') AND {$matchExpr}"
            );
            if ($stmt !== false) {
                $stmt->execute($bind);
            }
        } catch (PDOException $e) {
            error_log('[SqlWorkflowProcessCadenceRepository::cancelPendingQueueSteps] ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $options */
    public function insertFollowupCalendarRow(
        ?string $prefix,
        string $mod,
        int $recId,
        string $subject,
        string $startAt,
        int $owner,
        array $options = [],
    ): void {
        $resolvedPrefix = $this->resolvePrefix($prefix);
        $calTable = $resolvedPrefix . 'mod_calendar_records';
        $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $calTable) : [];
        if ($this->pdo === null || !isset($cols['subject'], $cols['start_date'])) {
            return;
        }
        $endAt = isset($options['end_at']) && is_string($options['end_at']) && $options['end_at'] !== ''
            ? $options['end_at']
            : $this->computeDefaultEndDate($startAt);
        $actor = max(1, $owner);
        $row = [
            'subject' => $subject, 'status' => 'planned', 'event_type' => (string) ($options['event_type'] ?? 'call'),
            'start_date' => $startAt, 'end_date' => $endAt, 'process_ref' => "{$mod}:{$recId}",
            'owner' => $actor, 'created_by' => $actor, 'created_at' => gmdate(self::DT_FMT), 'special_access' => 1,
        ];

        $this->executeSchemaInsert($calTable, $cols, $row, 'insertFollowupCalendarRow');
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $row
     */
    private function executeSchemaInsert(string $table, array $cols, array $row, string $ctx): void
    {
        $insertCols = array_values(array_filter(array_keys($row), static fn(string $c): bool => isset($cols[$c])));
        if ($insertCols === [] || $this->pdo === null) {
            return;
        }
        $colSql = implode(
            ', ',
            array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $insertCols)
        );
        $phSql = implode(', ', array_map(static fn(string $c): string => ':' . $c, $insertCols));
        $bind = [];
        foreach ($insertCols as $c) {
            $bind[':' . $c] = $row[$c];
        }
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO ' . SqlIdentifierValidator::quote($table) . " ({$colSql}) VALUES ({$phSql})"
            );
            if ($stmt !== false) {
                $stmt->execute($bind);
            }
        } catch (PDOException $e) {
            error_log("[SqlWorkflowProcessCadenceRepository::{$ctx}] " . $e->getMessage());
        }
    }

    private function computeDefaultEndDate(string $startAt): string
    {
        try {
            return (new DateTimeImmutable($startAt, new DateTimeZone('UTC')))
                ->modify('+30 minutes')
                ->format(self::DT_FMT);
        } catch (Exception) {
            return $startAt;
        }
    }

    /** @return list<int> */
    private function extractExplicitCandidateIds(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('intval', $raw), static fn(int $id): bool => $id > 0));
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw)), static fn(int $id): bool => $id > 0));
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{0: string|null, 1: list<string>}
     */
    private function resolveTerminalStageValues(string $mod, array $cols, string $prefix): array
    {
        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $cfg = $procRepo->findModuleProcessConfig($mod, $prefix);
        $stageCol = ($cfg?->stageField !== null && isset($cols[$cfg->stageField])) ? $cfg->stageField : null;
        if ($stageCol === null) { return [null, []]; }
        $vals = [];
        foreach ($procRepo->findStageOptions($mod, $stageCol, $prefix) as $opt) {
            if ($opt->isTerminal()) { $vals[] = $opt->value; }
        }

        return [$stageCol, $vals];
    }

    /**
     * @param list<int|string> $bind
     * @param array<int, int>  $counts
     */
    private function populateWorkloadCounts(string $sql, array $bind, array &$counts): void
    {
        if ($this->pdo === null) { return; }
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt === false) { return; }
            $stmt->execute($bind);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $uid = (int) ($r['owner'] ?? 0);
                if (isset($counts[$uid])) { $counts[$uid] = (int) ($r['cnt'] ?? 0); }
            }
        } catch (PDOException $e) {
            error_log('[SqlWorkflowProcessCadenceRepository::populateWorkloadCounts] ' . $e->getMessage());
        }
    }

    private function resolveUsersTable(string $prefix): ?string
    {
        $tbl = $prefix . 'mod_users_records';
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($tbl)) {
            return null;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tbl) !== [] ? $tbl : null;
    }

    private function resolveQueueTable(string $prefix): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $tbl = $prefix . 'mod_queue_records';

        return SqlIdentifierValidator::isValid($tbl) && SqlTableSchemaHelper::getTableColumns($this->pdo, $tbl) !== []
            ? $tbl
            : null;
    }

    private function resolvePrefix(?string $prefix, bool $useDefault = true): string
    {
        $candidate = $prefix !== null ? trim($prefix) : '';
        if (TierRegistry::isValidPrefix((string) ($candidate))) {
            return $candidate;
        }
        if ($useDefault && TierRegistry::isValidPrefix((string) ($this->defaultPrefix))) {
            return $this->defaultPrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
