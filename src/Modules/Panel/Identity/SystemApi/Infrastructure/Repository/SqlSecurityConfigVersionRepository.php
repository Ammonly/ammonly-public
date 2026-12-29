<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Domain\Repository\SecurityConfigVersionRepositoryInterface;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use PDOException;

/**
 * SQL repository persisting immutable security/API configuration snapshots per tier.
 */
final readonly class SqlSecurityConfigVersionRepository implements SecurityConfigVersionRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix ?? AppTier::panel()->prefix());
    }

    public function recordVersion(
        string $entityType,
        int $entityId,
        int $tierId,
        ?array $beforeSnapshot,
        array $afterSnapshot,
        int $actorId,
        string $reason = 'configuration_update',
    ): int {
        $table = $this->resolveVersionTable($tierId);
        $requestId = isset($afterSnapshot['_request_id']) && is_string($afterSnapshot['_request_id'])
            ? $afterSnapshot['_request_id']
            : null;
        unset($afterSnapshot['_request_id']);
        $beforeJson = $beforeSnapshot !== null
            ? (string) json_encode($this->redactSensitiveKeys($beforeSnapshot), JSON_UNESCAPED_SLASHES)
            : null;
        $afterJson = (string) json_encode($this->redactSensitiveKeys($afterSnapshot), JSON_UNESCAPED_SLASHES);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $nextVersion = $this->resolveNextVersionNumber($table, $entityType, $entityId, $tierId);
            $hash = hash('sha256', $entityType . ':' . $entityId . ':' . $nextVersion . ':' . $afterJson);
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$table}`
                 (`entity_type`, `entity_id`, `tier_id`, `version_no`, `change_reason`,
                  `before_snapshot`, `after_snapshot`, `snapshot_hash`, `actor_id`, `request_id`, `special_access`)
                 VALUES (:etype, :eid, :tid, :ver, :reason, :before_json, :after_json, :hash, :actor, :req_id, 1)"
            );
            $stmt->execute([
                'etype'       => trim($entityType),
                'eid'         => $entityId,
                'tid'         => $tierId,
                'ver'         => $nextVersion,
                'reason'      => substr(trim($reason), 0, 191),
                'before_json' => $beforeJson,
                'after_json'  => $afterJson,
                'hash'        => $hash,
                'actor'       => max(0, $actorId),
                'req_id'      => $requestId,
            ]);
            if ($startedTx) {
                $this->pdo->commit();
            }

            return $nextVersion;
        } catch (PDOException $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[SqlSecurityConfigVersionRepository] recordVersion failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public function listVersions(string $entityType, int $entityId, int $tierId, int $limit = 20): array
    {
        $table = $this->resolveVersionTable($tierId);
        $safeLimit = max(1, min(100, $limit));

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `entity_type`, `entity_id`, `tier_id`, `version_no`, `change_reason`,
                        `before_snapshot`, `after_snapshot`, `snapshot_hash`, `actor_id`, `request_id`, `created_at`
                 FROM `{$table}`
                 WHERE `special_access` = 1 AND `tier_id` = :tid AND `entity_type` = :etype AND `entity_id` = :eid
                 ORDER BY `version_no` DESC
                 LIMIT {$safeLimit}"
            );
            $stmt->execute([
                'tid'   => $tierId,
                'etype' => trim($entityType),
                'eid'   => $entityId,
            ]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return array_map([$this, 'normalizeVersionRow'], $rows);
        } catch (PDOException $e) {
            error_log('[SqlSecurityConfigVersionRepository] listVersions notice: ' . $e->getMessage());

            return [];
        }
    }

    private function resolveNextVersionNumber(string $table, string $entityType, int $entityId, int $tierId): int
    {
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $lockSuffix = $driver === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`version_no`), 0) + 1
             FROM `{$table}`
             WHERE `tier_id` = :tid AND `entity_type` = :etype AND `entity_id` = :eid{$lockSuffix}"
        );
        $stmt->execute([
            'tid'   => $tierId,
            'etype' => trim($entityType),
            'eid'   => $entityId,
        ]);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return is_numeric($val) && (int) $val > 0 ? (int) $val : 1;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function redactSensitiveKeys(array $snapshot): array
    {
        $blocked = ['key_hash', 'secret_hash', 'password_hash', 'raw_api_key', 'raw_secret'];
        $clean = [];
        foreach ($snapshot as $key => $value) {
            $clean[$key] = in_array(strtolower((string) $key), $blocked, true) ? '[REDACTED]' : $value;
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeVersionRow(array $row): array
    {
        $row['id'] = (int) ($row['id'] ?? 0);
        $row['entity_id'] = (int) ($row['entity_id'] ?? 0);
        $row['tier_id'] = (int) ($row['tier_id'] ?? 1);
        $row['version_no'] = (int) ($row['version_no'] ?? 1);
        $row['actor_id'] = (int) ($row['actor_id'] ?? 1);
        $row['before_snapshot'] = is_string($row['before_snapshot'] ?? null)
            ? JsonArrayHelper::decode($row['before_snapshot'])
            : null;
        $row['after_snapshot'] = is_string($row['after_snapshot'] ?? null)
            ? JsonArrayHelper::decode($row['after_snapshot'])
            : [];
        $row['diff'] = self::computeDiff(
            is_array($row['before_snapshot']) ? $row['before_snapshot'] : null,
            is_array($row['after_snapshot']) ? $row['after_snapshot'] : []
        );

        return $row;
    }

    /**
     * Finds a specific version snapshot (`version_no`) for rollback.
     *
     * @return array<string, mixed>|null
     */
    public function findVersion(string $entityType, int $entityId, int $tierId, int $versionNo): ?array
    {
        $table = $this->resolveVersionTable($tierId);
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `entity_type`, `entity_id`, `tier_id`, `version_no`, `change_reason`,
                        `before_snapshot`, `after_snapshot`, `snapshot_hash`, `actor_id`, `request_id`, `created_at`
                 FROM `{$table}`
                 WHERE `special_access` = 1 AND `tier_id` = :tid
                   AND `entity_type` = :etype AND `entity_id` = :eid AND `version_no` = :ver
                 LIMIT 1"
            );
            $stmt->execute([
                'tid'   => $tierId,
                'etype' => trim($entityType),
                'eid'   => $entityId,
                'ver'   => $versionNo,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $this->normalizeVersionRow($row) : null;
        } catch (PDOException $e) {
            error_log('[SqlSecurityConfigVersionRepository] findVersion notice: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Computes key-by-key diff between `before` and `after` snapshots.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>      $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    public static function computeDiff(?array $before, array $after): array
    {
        if ($before === null) {
            return [];
        }
        $keys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
        $diff = [];
        foreach ($keys as $key) {
            $oldVal = $before[$key] ?? null;
            $newVal = $after[$key] ?? null;
            if ($oldVal !== $newVal) {
                $diff[(string) $key] = ['from' => $oldVal, 'to' => $newVal];
            }
        }

        return $diff;
    }

    private function resolveVersionTable(int $tierId): string
    {
        $fallback = $this->tablePrefix . 'core_security_config_versions';
        $tierPrefix = \App\Core\Tier\Domain\Model\AppTier::tryFromTierId($tierId)?->prefix();
        if ($tierPrefix === null || $tierPrefix === $this->tablePrefix) {
            return $fallback;
        }
        $candidate = $tierPrefix . 'core_security_config_versions';
        $resolved = $fallback;
        try {
            $stmt = $this->pdo->query("SELECT 1 FROM `{$candidate}` LIMIT 1");
            if ($stmt !== false) {
                $stmt->closeCursor();
                $resolved = $candidate;
            }
        } catch (PDOException) {
            $resolved = $fallback;
        }

        return $resolved;
    }
}
