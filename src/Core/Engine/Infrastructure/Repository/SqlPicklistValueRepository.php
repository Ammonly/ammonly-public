<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use InvalidArgumentException;
use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Dto\AbstractPicklistValueDto;
use App\Core\Engine\Application\Hook\MetadataCatalogCacheInvalidationHook;
use App\Core\Engine\Domain\Repository\PicklistValueRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * SQL persistence implementation of PicklistValueRepositoryInterface with LRU + epoch-invalidated APCu caching.
 */
final class SqlPicklistValueRepository implements PicklistValueRepositoryInterface, ResettableCacheInterface
{
    private const int MAX_PICKLIST_CACHE = 128;
    private const int MAX_VALUE_CACHE = 512;
    private const string WHERE_ID_PICKLIST = 'WHERE id = :id AND picklist_id = :pid';
    private const string SQL_UPDATE_PREFIX = 'UPDATE ';
    private const string APCU_EPOCH_KEY = 'ammonly_picklist_vals_epoch';
    private const string LOCK_SELECT_COLS = 'locks_record_edit, is_lock_irreversible, required_transition_action, '
        . 'unlock_action, lock_exempt_fields_json';
    private const string LOCK_SET_CLAUSE = 'locks_record_edit = :lock_edit, is_lock_irreversible = :lock_irrev, '
        . 'required_transition_action = :req_act, unlock_action = :unl_act, lock_exempt_fields_json = :exempt_json';

    /** @var array<string, array<int, array<string, mixed>>> */
    private static array $picklistCache = [];
    /** @var array<string, array<string, mixed>|null> */
    private static array $valueCache = [];

    private readonly string $tablePrefix;

    public function __construct(private readonly PDO $pdo, ?string $tablePrefix = null)
    {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!TierRegistry::isValidPrefix((string) $prefix)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid tier table prefix "%s". Expected one of: %s.',
                (string) $prefix,
                implode(', ', TierRegistry::prefixes())
            ));
        }
        $this->tablePrefix = $prefix;
    }

    public static function clearCache(): void
    {
        self::$picklistCache = [];
        self::$valueCache = [];
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    public function findPicklistName(int $picklistId): string
    {
        $rawTable = $this->tablePrefix . 'core_picklist_records';
        if (!isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable)['name'])) {
            return '';
        }
        $quoted = SqlIdentifierValidator::quote($rawTable);
        $stmt = $this->pdo->prepare("SELECT `name` FROM {$quoted} WHERE `id` = :id");
        $stmt->execute([':id' => $picklistId]);
        $val = $stmt->fetchColumn();

        return is_string($val) ? trim($val) : '';
    }

    private function picklistValueTableName(): string
    {
        return $this->tablePrefix . 'core_picklist_value_records';
    }

    private function picklistValueTable(): string
    {
        return SqlIdentifierValidator::quote($this->picklistValueTableName());
    }

    private function extraFindValueColumns(): string
    {
        if (!SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return '';
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->picklistValueTableName());
        $extra = isset($cols['locks_record_edit']) ? ', ' . self::LOCK_SELECT_COLS : '';

        return $extra . (isset($cols['is_editable']) ? ', is_editable' : '');
    }

    private function supportsLockPolicyColumns(): bool
    {
        if (!SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return false;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->picklistValueTableName());

        return isset($cols['locks_record_edit']);
    }

    private function resolveApcuKey(string $scope): ?string
    {
        if (
            PHP_SAPI === 'cli'
            || !function_exists('apcu_enabled')
            || !apcu_enabled()
            || !SqlModuleCatalogReader::isRealDriver($this->pdo)
            || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        ) {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_picklist_vals_v1:{$epoch}:{$this->tablePrefix}:{$scope}";
    }

    /** @return array<int, array<string, mixed>>|null */
    private function readCachedPicklistRows(string $cacheKey, ?string $apcuKey): ?array
    {
        $cached = BoundedLruMap::get(self::$picklistCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $hit = false;
        $apcuRows = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if ($hit && is_array($apcuRows)) {
            BoundedLruMap::put(self::$picklistCache, $cacheKey, $apcuRows, self::MAX_PICKLIST_CACHE, self::class);
            return $apcuRows;
        }

        return null;
    }

    /** {@inheritdoc} */
    public function listByPicklistId(int $picklistId): array
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':' . $picklistId;
        $apcuKey = $this->resolveApcuKey('list:' . $picklistId);
        $cached = $this->readCachedPicklistRows($cacheKey, $apcuKey);
        if ($cached !== null) {
            return $cached;
        }

        $lockCols = $this->supportsLockPolicyColumns() ? self::LOCK_SELECT_COLS . ', ' : '';
        $sql = 'SELECT id, picklist_id, value, short_code, label, sort_order, color, icon_class, '
            . 'stage_category, default_probability, sla_max_hours, requires_reason_picklist_id, stage_hint, '
            . $lockCols . 'is_default, is_editable, is_active, is_pending_delete, created_at, updated_at '
            . 'FROM ' . $this->picklistValueTable()
            . ' WHERE picklist_id = :picklist_id ORDER BY sort_order ASC, id ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':picklist_id' => $picklistId]);
            /** @var array<int, array<string, mixed>> $result */
            $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            BoundedLruMap::put(self::$picklistCache, $cacheKey, $result, self::MAX_PICKLIST_CACHE, self::class);
            if ($apcuKey !== null && function_exists('apcu_store')) {
                apcu_store($apcuKey, $result, 300);
            }

            return $result;
        } catch (Exception $e) {
            error_log('[SqlPicklistValueRepository] listByPicklistId error: ' . $e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function createValue(int $picklistId, array $data, int $userId): int
    {
        $this->invalidateTierCaches();
        $hasLock = $this->supportsLockPolicyColumns();
        $lockCols = $hasLock ? self::LOCK_SELECT_COLS . ', ' : '';
        $lockVals = $hasLock ? ':lock_edit, :lock_irrev, :req_act, :unl_act, :exempt_json, ' : '';
        $insertSql = 'INSERT INTO ' . $this->picklistValueTable() . ' '
            . '(picklist_id, value, short_code, label, sort_order, color, icon_class, stage_category, '
            . 'default_probability, sla_max_hours, requires_reason_picklist_id, stage_hint, '
            . $lockCols . 'is_default, is_editable, is_active, created_by, owner, created_at, updated_at) '
            . 'VALUES (:pid, :val, :scode, :lbl, :sort, :clr, :ico, :scat, :prob, :sla, :req_pid, :hint, '
            . $lockVals . ':def, :edit, :act, :created_by, :owner, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)';

        try {
            $params = self::buildCoreValueBindings($picklistId, $data)
                + [':sort' => (int) ($data['sort_order'] ?? 10), ':created_by' => $userId, ':owner' => $userId]
                + ($hasLock ? self::buildLockPolicyBindings($data) : []);
            $this->pdo->prepare($insertSql)->execute($params);

            return (int) $this->pdo->lastInsertId();
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] createValue error: ' . $e->getMessage());
            return 0;
        }
    }

    /** {@inheritdoc} */
    public function updateValue(int $valueId, int $picklistId, array $data): bool
    {
        $this->invalidateTierCaches();
        $hasLock = $this->supportsLockPolicyColumns();
        $lockSet = $hasLock ? self::LOCK_SET_CLAUSE . ', ' : '';
        $updateSql = self::SQL_UPDATE_PREFIX . $this->picklistValueTable() . ' '
            . 'SET value = :val, short_code = :scode, label = :lbl, color = :clr, icon_class = :ico, '
            . 'stage_category = :scat, default_probability = :prob, sla_max_hours = :sla, '
            . 'requires_reason_picklist_id = :req_pid, stage_hint = :hint, '
            . $lockSet . 'is_default = :def, is_editable = :edit, is_active = :act ' . self::WHERE_ID_PICKLIST;

        try {
            $params = self::buildCoreValueBindings($picklistId, $data)
                + [':id' => $valueId]
                + ($hasLock ? self::buildLockPolicyBindings($data) : []);

            return $this->pdo->prepare($updateSql)->execute($params);
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] updateValue error: ' . $e->getMessage());
            return false;
        }
    }

    /** {@inheritdoc} */
    public function updateStageMetadata(int $valueId, int $picklistId, array $data): bool
    {
        $this->invalidateTierCaches();
        $hasLock = $this->supportsLockPolicyColumns();
        $lockSet = $hasLock ? ', ' . self::LOCK_SET_CLAUSE . ' ' : ' ';
        $sql = self::SQL_UPDATE_PREFIX . $this->picklistValueTable() . ' '
            . 'SET stage_category = :scat, default_probability = :prob, sla_max_hours = :sla, '
            . 'requires_reason_picklist_id = :req_pid, stage_hint = :hint' . $lockSet . self::WHERE_ID_PICKLIST;

        try {
            return $this->pdo->prepare($sql)->execute([
                ':scat' => self::normalizeStageCategory($data['stage_category'] ?? null),
                ':prob' => self::normalizeNullableInt($data['default_probability'] ?? null),
                ':sla' => self::normalizeNullableInt($data['sla_max_hours'] ?? null),
                ':req_pid' => self::normalizeNullableInt($data['requires_reason_picklist_id'] ?? null),
                ':hint' => self::normalizeNullableString($data['stage_hint'] ?? null),
                ':id' => $valueId, ':pid' => $picklistId,
            ] + ($hasLock ? self::buildLockPolicyBindings($data) : []));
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
        $sql = 'SELECT id, value, label' . $this->extraFindValueColumns()
            . ' FROM ' . $this->picklistValueTable() . ' ' . self::WHERE_ID_PICKLIST;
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
        $row = $this->findValue($valueId, $picklistId);

        return is_array($row) && isset($row['value']) ? (string) $row['value'] : null;
    }

    /** {@inheritdoc} */
    public function markPendingDelete(int $valueId, int $picklistId): bool
    {
        $this->invalidateTierCaches();
        $sql = self::SQL_UPDATE_PREFIX . $this->picklistValueTable()
            . ' SET is_pending_delete = 1, is_active = 0 ' . self::WHERE_ID_PICKLIST;
        try {
            return $this->pdo->prepare($sql)->execute([':id' => $valueId, ':pid' => $picklistId]);
        } catch (\PDOException $e) {
            error_log('[SqlPicklistValueRepository] markPendingDelete error: ' . $e->getMessage());
            return false;
        }
    }

    /** {@inheritdoc} */
    public function reorderValues(int $picklistId, array $orderIds): bool
    {
        $this->invalidateTierCaches();
        $sql = self::SQL_UPDATE_PREFIX . $this->picklistValueTable()
            . ' SET sort_order = :sort ' . self::WHERE_ID_PICKLIST;
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare($sql);
            $sort = 10;
            foreach ($orderIds as $itemValId) {
                $stmt->execute([':sort' => $sort, ':id' => (int) $itemValId, ':pid' => $picklistId]);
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

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private static function buildCoreValueBindings(int $picklistId, array $data): array
    {
        return [
            ':pid' => $picklistId, ':val' => (string) ($data['value'] ?? ''),
            ':scode' => $data['short_code'] ?? null, ':lbl' => (string) ($data['label'] ?? ''),
            ':clr' => $data['color'] ?? null, ':ico' => $data['icon_class'] ?? null,
            ':scat' => self::normalizeStageCategory($data['stage_category'] ?? null),
            ':prob' => self::normalizeNullableInt($data['default_probability'] ?? null),
            ':sla' => self::normalizeNullableInt($data['sla_max_hours'] ?? null),
            ':req_pid' => self::normalizeNullableInt($data['requires_reason_picklist_id'] ?? null),
            ':hint' => self::normalizeNullableString($data['stage_hint'] ?? null),
            ':def' => (int) ($data['is_default'] ?? 0), ':edit' => (int) ($data['is_editable'] ?? 1),
            ':act' => (int) ($data['is_active'] ?? 1),
        ];
    }

    /** @param array<string, mixed> $data @return array<string, int|string|null> */
    private static function buildLockPolicyBindings(array $data): array
    {
        $rawExempt = $data['lock_exempt_fields_json'] ?? $data['lock_exempt_fields'] ?? null;
        $parsedExempt = AbstractPicklistValueDto::parseLockExemptFields($rawExempt);
        $exemptJson = null;
        if ($parsedExempt !== null) {
            $encoded = json_encode($parsedExempt, JSON_UNESCAPED_UNICODE);
            $exemptJson = is_string($encoded) ? $encoded : null;
        }

        return [
            ':lock_edit' => !empty($data['locks_record_edit']) ? 1 : 0,
            ':lock_irrev' => !empty($data['is_lock_irreversible']) ? 1 : 0,
            ':req_act' => self::normalizeNullableString($data['required_transition_action'] ?? null),
            ':unl_act' => self::normalizeNullableString($data['unlock_action'] ?? null),
            ':exempt_json' => $exemptJson,
        ];
    }

    private static function normalizeNullableString(mixed $val): ?string
    {
        return (is_string($val) && trim($val) !== '') ? trim($val) : null;
    }
}
