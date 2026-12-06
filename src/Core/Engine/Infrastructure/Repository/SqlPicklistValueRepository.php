<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Hook\MetadataCatalogCacheInvalidationHook;
use App\Core\Engine\Domain\Repository\PicklistValueRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * SQL persistence implementation of PicklistValueRepositoryInterface.
 */
final class SqlPicklistValueRepository implements PicklistValueRepositoryInterface, ResettableCacheInterface
{
    private const int MAX_PICKLIST_CACHE = 128;
    private const int MAX_VALUE_CACHE = 512;
    private const string WHERE_ID_PICKLIST = 'WHERE id = :id AND picklist_id = :pid';

    /** @var array<string, array<int, array<string, mixed>>> */
    private static array $picklistCache = [];

    /** @var array<string, array<string, mixed>|null> */
    private static array $valueCache = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix((string) ($prefix))) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $prefix)
            );
        }
        $this->tablePrefix = $prefix;
    }

    public static function clearCache(): void
    {
        self::$picklistCache = [];
        self::$valueCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    private function picklistValueTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'core_picklist_value_records');
    }

    /** {@inheritdoc} */
    public function listByPicklistId(int $picklistId): array
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':' . $picklistId;
        $cached = BoundedLruMap::get(self::$picklistCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $table = $this->picklistValueTable();
        $sql = 'SELECT id, picklist_id, value, short_code, label, sort_order, color, icon_class, '
            . 'stage_category, default_probability, sla_max_hours, requires_reason_picklist_id, stage_hint, '
            . 'is_default, is_editable, is_active, is_pending_delete, created_at, updated_at '
            . "FROM {$table} "
            . 'WHERE picklist_id = :picklist_id '
            . 'ORDER BY sort_order ASC, id ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':picklist_id' => $picklistId]);
            /** @var array<int, array<string, mixed>> $result */
            $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            BoundedLruMap::put(self::$picklistCache, $cacheKey, $result, self::MAX_PICKLIST_CACHE, self::class);

            return $result;
        } catch (Exception $e) {
            error_log('[SqlPicklistValueRepository] listByPicklistId error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * {@inheritdoc}
     */
    public function createValue(int $picklistId, array $data, int $userId): int
    {
        $this->invalidateTierCaches();
        $table = $this->picklistValueTable();
        $insertSql = "INSERT INTO {$table} "
            . '(picklist_id, value, short_code, label, sort_order, color, icon_class, stage_category, '
            . 'default_probability, sla_max_hours, requires_reason_picklist_id, stage_hint, '
            . 'is_default, is_editable, is_active, created_by, owner, created_at, updated_at) '
            . 'VALUES (:pid, :val, :scode, :lbl, :sort, :clr, :ico, :scat, :prob, :sla, :req_pid, :hint, '
            . ':def, :edit, :act, :created_by, :owner, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)';

        try {
            $stmt = $this->pdo->prepare($insertSql);
            $stmt->execute([
                ':pid'        => $picklistId,
                ':val'        => (string) ($data['value'] ?? ''),
                ':scode'      => $data['short_code'] ?? null,
                ':lbl'        => (string) ($data['label'] ?? ''),
                ':sort'       => (int) ($data['sort_order'] ?? 10),
                ':clr'        => $data['color'] ?? null,
                ':ico'        => $data['icon_class'] ?? null,
                ':scat'       => self::normalizeStageCategory($data['stage_category'] ?? null),
                ':prob'       => self::normalizeNullableInt($data['default_probability'] ?? null),
                ':sla'        => self::normalizeNullableInt($data['sla_max_hours'] ?? null),
                ':req_pid'    => self::normalizeNullableInt($data['requires_reason_picklist_id'] ?? null),
                ':hint'       => self::normalizeNullableString($data['stage_hint'] ?? null),
                ':def'        => (int) ($data['is_default'] ?? 0),
                ':edit'       => (int) ($data['is_editable'] ?? 1),
                ':act'        => (int) ($data['is_active'] ?? 1),
                ':created_by' => $userId,
                ':owner'      => $userId,
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] createValue error: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updateValue(int $valueId, int $picklistId, array $data): bool
    {
        $this->invalidateTierCaches();
        $table = $this->picklistValueTable();
        $updateSql = "UPDATE {$table} "
            . 'SET value = :val, short_code = :scode, label = :lbl, color = :clr, icon_class = :ico, '
            . 'stage_category = :scat, default_probability = :prob, sla_max_hours = :sla, '
            . 'requires_reason_picklist_id = :req_pid, stage_hint = :hint, '
            . 'is_default = :def, is_editable = :edit, is_active = :act '
            . self::WHERE_ID_PICKLIST;

        try {
            $updateStmt = $this->pdo->prepare($updateSql);

            return $updateStmt->execute([
                ':val'     => (string) ($data['value'] ?? ''),
                ':scode'   => $data['short_code'] ?? null,
                ':lbl'     => (string) ($data['label'] ?? ''),
                ':clr'     => $data['color'] ?? null,
                ':ico'     => $data['icon_class'] ?? null,
                ':scat'    => self::normalizeStageCategory($data['stage_category'] ?? null),
                ':prob'    => self::normalizeNullableInt($data['default_probability'] ?? null),
                ':sla'     => self::normalizeNullableInt($data['sla_max_hours'] ?? null),
                ':req_pid' => self::normalizeNullableInt($data['requires_reason_picklist_id'] ?? null),
                ':hint'    => self::normalizeNullableString($data['stage_hint'] ?? null),
                ':def'     => (int) ($data['is_default'] ?? 0),
                ':edit'    => (int) ($data['is_editable'] ?? 1),
                ':act'     => (int) ($data['is_active'] ?? 1),
                ':id'      => $valueId,
                ':pid'     => $picklistId,
            ]);
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] updateValue error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function updateStageMetadata(int $valueId, int $picklistId, array $data): bool
    {
        $this->invalidateTierCaches();
        $table = $this->picklistValueTable();
        $sql = "UPDATE {$table} "
            . 'SET stage_category = :scat, default_probability = :prob, sla_max_hours = :sla, '
            . 'requires_reason_picklist_id = :req_pid, stage_hint = :hint '
            . self::WHERE_ID_PICKLIST;

        try {
            $stmt = $this->pdo->prepare($sql);

            return $stmt->execute([
                ':scat'    => self::normalizeStageCategory($data['stage_category'] ?? null),
                ':prob'    => self::normalizeNullableInt($data['default_probability'] ?? null),
                ':sla'     => self::normalizeNullableInt($data['sla_max_hours'] ?? null),
                ':req_pid' => self::normalizeNullableInt($data['requires_reason_picklist_id'] ?? null),
                ':hint'    => self::normalizeNullableString($data['stage_hint'] ?? null),
                ':id'      => $valueId,
                ':pid'     => $picklistId,
            ]);
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] updateStageMetadata error: ' . $e->getMessage());

            return false;
        }
    }

    public function findValue(int $valueId, int $picklistId): ?array
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':' . $picklistId . ':' . $valueId;
        if (BoundedLruMap::has(self::$valueCache, $cacheKey)) {
            return BoundedLruMap::get(self::$valueCache, $cacheKey);
        }

        $table = $this->picklistValueTable();
        $sql = "SELECT id, value, label FROM {$table} " . self::WHERE_ID_PICKLIST;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $valueId, ':pid' => $picklistId]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $result = $row !== false ? $row : null;
            BoundedLruMap::put(self::$valueCache, $cacheKey, $result, self::MAX_VALUE_CACHE, self::class);

            return $result;
        } catch (Exception $e) {
            error_log('[SqlPicklistValueRepository] findValue error: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function getValueCode(int $valueId, int $picklistId): ?string
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':' . $picklistId . ':' . $valueId;
        $cached = BoundedLruMap::get(self::$valueCache, $cacheKey);
        if (is_array($cached) && isset($cached['value'])) {
            return (string) $cached['value'];
        }

        $table = $this->picklistValueTable();
        $sql = "SELECT value FROM {$table} " . self::WHERE_ID_PICKLIST;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $valueId, ':pid' => $picklistId]);
            $code = $stmt->fetchColumn();
            $stmt->closeCursor();

            return is_string($code) ? $code : null;
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] getValueCode error: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function markPendingDelete(int $valueId, int $picklistId): bool
    {
        $this->invalidateTierCaches();
        $table = $this->picklistValueTable();
        $sql = "UPDATE {$table} SET is_pending_delete = 1, is_active = 0 " . self::WHERE_ID_PICKLIST;

        try {
            $stmt = $this->pdo->prepare($sql);

            return $stmt->execute([':id' => $valueId, ':pid' => $picklistId]);
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] markPendingDelete error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    public function reorderValues(int $picklistId, array $orderIds): bool
    {
        $this->invalidateTierCaches();
        $table = $this->picklistValueTable();
        $sql = "UPDATE {$table} SET sort_order = :sort WHERE id = :id AND picklist_id = :pid";
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $sort = 10;
            foreach ($orderIds as $itemValId) {
                $stmt->execute([
                    ':sort' => $sort,
                    ':id'   => (int) $itemValId,
                    ':pid'  => $picklistId,
                ]);
                $sort += 10;
            }
            if ($ownTx) {
                $this->pdo->commit();
            }

            return true;
        } catch (\PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[SqlPicklistValueRepository] reorderValues error: ' . $e->getMessage());

            return false;
        }
    }

    private function invalidateTierCaches(): void
    {
        self::clearCache();
        MetadataCatalogCacheInvalidationHook::purgeTierByPrefix($this->tablePrefix);
    }

    private static function normalizeStageCategory(mixed $val): string
    {
        $cat = is_string($val) ? strtolower(trim($val)) : '';

        return in_array($cat, ['open', 'won', 'lost', 'cancelled', 'on_hold'], true) ? $cat : 'open';
    }

    private static function normalizeNullableInt(mixed $val): ?int
    {
        return ($val !== null && $val !== '' && is_numeric($val)) ? (int) $val : null;
    }

    private static function normalizeNullableString(mixed $val): ?string
    {
        return (is_string($val) && trim($val) !== '') ? trim($val) : null;
    }
}
