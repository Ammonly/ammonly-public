<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistRelationRecord;
use App\Modules\Panel\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;
use PDO;
use PDOException;

/** PDO repository for Checklist definitions and persistent execution relations. */
final readonly class SqlChecklistRepository implements ChecklistRepositoryInterface
{
    private const array ALLOWED_COLORS = [
        'primary', 'secondary', 'success', 'danger', 'warning', 'info', 'blue', 'azure', 'indigo',
        'purple', 'pink', 'red', 'orange', 'yellow', 'lime', 'green', 'teal', 'cyan',
    ];
    private const string TABLE_ITEMS = 'mod_checklist_records';
    private const string TABLE_RELATIONS = 'rel_checklist_records';
    private const string SQL_SELECT = 'SELECT ';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string SELECT_ITEM_COLUMNS = '`id`, `task_code`, `name`, `target_module`, `stage_field`, '
        . '`stage_value`, `parent_id`, `depends_on_id`, `enforcement_mode`, `weight`, `sort_order`, '
        . '`hint_text`, `stage_hint_text`, `visibility_conditions`, `completion_conditions`, `is_active`, '
        . '`special_access`';
    private const string SELECT_REL_COLUMNS =
        'r.`id`, r.`target_module`, r.`target_record_id`, r.`checklist_id`, r.`execution_status`, '
        . 'r.`is_completed`, r.`stage_field`, r.`stage_value`, r.`item_title_snapshot`, r.`weight_snapshot`, '
        . 'r.`completion_note`, r.`completed_by`, r.`completed_at`, r.`revoked_by`, r.`revoked_at`, '
        . 'r.`execution_count`, r.`created_at`, r.`updated_at`, '
        . 'cu.`first_name` AS `completed_first_name`, cu.`last_name` AS `completed_last_name`, '
        . 'cu.`username` AS `completed_username`, ru.`first_name` AS `revoked_first_name`, '
        . 'ru.`last_name` AS `revoked_last_name`, ru.`username` AS `revoked_username`';

    private string $defaultPrefix;

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->defaultPrefix = SqlIdentifierValidator::assertWhitelisted($resolved, TierRegistry::prefixes());
    }

    public function hasActiveItemsForModule(string $targetModule, ?string $prefixOverride = null): bool
    {
        $table = $this->resolveTable(self::TABLE_ITEMS, $prefixOverride);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$table} WHERE `target_module` = :module"
            . ' AND `special_access` = 1 AND `is_active` = 1 LIMIT 1'
        );
        $stmt->execute([':module' => $targetModule]);
        return in_array($stmt->fetchColumn(), [1, '1'], true);
    }

    public function findItemsByModule(
        string $targetModule, bool $activeOnly = true, ?string $prefixOverride = null
    ): array {
        $table = $this->resolveTable(self::TABLE_ITEMS, $prefixOverride);
        $activeClause = $activeOnly ? ' AND `is_active` = 1' : '';
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT . self::SELECT_ITEM_COLUMNS
            . " FROM {$table} WHERE `target_module` = :module AND `special_access` = 1{$activeClause}"
            . ' ORDER BY `sort_order` ASC, `id` ASC'
        );
        $stmt->execute([':module' => $targetModule]);
        return array_map(ChecklistItemDefinition::fromDatabaseRow(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findItemById(int $checklistId, ?string $prefixOverride = null): ?ChecklistItemDefinition
    {
        $table = $this->resolveTable(self::TABLE_ITEMS, $prefixOverride);
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT . self::SELECT_ITEM_COLUMNS
            . " FROM {$table} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $checklistId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? ChecklistItemDefinition::fromDatabaseRow($row) : null;
    }

    public function findRelationsForRecord(
        string $targetModule, int $targetRecordId, ?string $prefixOverride = null
    ): array {
        $relTable = $this->resolveTable(self::TABLE_RELATIONS, $prefixOverride);
        $usrTable = $this->resolveTable('mod_users_records', $prefixOverride);
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT . self::SELECT_REL_COLUMNS . " FROM {$relTable} r"
            . " LEFT JOIN {$usrTable} cu ON cu.`id` = r.`completed_by`"
            . " LEFT JOIN {$usrTable} ru ON ru.`id` = r.`revoked_by`"
            . ' WHERE r.`target_module` = :module AND r.`target_record_id` = :record_id AND r.`special_access` = 1'
            . ' ORDER BY r.`updated_at` DESC, r.`id` DESC'
        );
        $stmt->execute([':module' => $targetModule, ':record_id' => $targetRecordId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rel = ChecklistRelationRecord::fromDatabaseRow($row);
            $map[$rel->checklistId] = $rel;
        }
        return $map;
    }

    public function markItemCompleted(
        ChecklistItemDefinition $item, int $targetRecordId, string $recordStageValue,
        int $actorUserId, ?string $note = null, ?string $prefixOverride = null
    ): ChecklistRelationRecord {
        return $this->upsertExecutionState(
            $item, $targetRecordId, $recordStageValue, $actorUserId, true, $note, $prefixOverride
        );
    }

    public function markItemRevoked(
        ChecklistItemDefinition $item, int $targetRecordId, string $recordStageValue,
        int $actorUserId, ?string $note = null, ?string $prefixOverride = null
    ): ChecklistRelationRecord {
        return $this->upsertExecutionState(
            $item, $targetRecordId, $recordStageValue, $actorUserId, false, $note, $prefixOverride
        );
    }

    private function upsertExecutionState(
        ChecklistItemDefinition $item, int $targetRecordId, string $recordStageValue,
        int $actorUserId, bool $completed, ?string $note, ?string $prefixOverride
    ): ChecklistRelationRecord {
        $relTable = $this->resolveTable(self::TABLE_RELATIONS, $prefixOverride);
        $now = gmdate(self::DATETIME_FORMAT);
        $stageVal = $recordStageValue !== '' ? $recordStageValue : $item->stageValue;

        return $this->runInTransaction(function () use (
            $item, $targetRecordId, $stageVal, $actorUserId, $completed, $note, $prefixOverride, $relTable, $now
        ): ChecklistRelationRecord {
            $existing = $this->findSingleRelation(
                $item->targetModule, $targetRecordId, $item->id, $prefixOverride, true
            );
            $cleanNote = $this->normalizeNote($note) ?? $existing?->completionNote;
            if ($existing === null) {
                $this->insertOrUpdateRelationRow($relTable, $this->buildInsertParams(
                    $item, $targetRecordId, $stageVal, $completed, $cleanNote, $actorUserId, $now
                ), $completed);
            } elseif ($completed) {
                $nextCount = $existing->isCompleted ? max(1, $existing->executionCount) : $existing->executionCount + 1;
                $this->pdo->prepare(
                    "UPDATE {$relTable} SET `execution_status` = :status, `is_completed` = 1, "
                    . '`stage_field` = :sfield, `stage_value` = :sval, `item_title_snapshot` = :title, '
                    . '`weight_snapshot` = :weight, `completion_note` = :note, `completed_by` = :comp_by, '
                    . '`completed_at` = :comp_at, `execution_count` = :exec_cnt, `special_access` = 1, '
                    . '`updated_at` = :now WHERE `id` = :id'
                )->execute([
                    ':status' => ChecklistRelationRecord::STATUS_COMPLETED, ':sfield' => $item->stageField,
                    ':sval' => $stageVal, ':title' => $item->name, ':weight' => $item->weight, ':note' => $cleanNote,
                    ':comp_by' => $actorUserId, ':comp_at' => $now, ':exec_cnt' => $nextCount, ':now' => $now,
                    ':id' => $existing->id,
                ]);
            } else {
                $this->pdo->prepare(
                    "UPDATE {$relTable} SET `execution_status` = :status, `is_completed` = 0, "
                    . '`completion_note` = :note, `revoked_by` = :rev_by, `revoked_at` = :rev_at, '
                    . '`special_access` = 1, `updated_at` = :now WHERE `id` = :id'
                )->execute([
                    ':status' => ChecklistRelationRecord::STATUS_REVOKED, ':note' => $cleanNote,
                    ':rev_by' => $actorUserId, ':rev_at' => $now, ':now' => $now, ':id' => $existing->id,
                ]);
            }

            return $this->requireSingleRelation($item->targetModule, $targetRecordId, $item->id, $prefixOverride);
        });
    }

    public function saveRelationNote(
        ChecklistItemDefinition $item, int $targetRecordId, string $recordStageValue,
        int $actorUserId, ?string $note, ?string $prefixOverride = null
    ): ChecklistRelationRecord {
        $relTable = $this->resolveTable(self::TABLE_RELATIONS, $prefixOverride);
        $now = gmdate(self::DATETIME_FORMAT);
        $cleanNote = $this->normalizeNote($note);
        $stageVal = $recordStageValue !== '' ? $recordStageValue : $item->stageValue;

        return $this->runInTransaction(function () use (
            $item, $targetRecordId, $stageVal, $actorUserId, $cleanNote, $prefixOverride, $relTable, $now
        ): ChecklistRelationRecord {
            $existing = $this->findSingleRelation(
                $item->targetModule, $targetRecordId, $item->id, $prefixOverride, true
            );
            if ($existing === null) {
                $params = $this->buildInsertParams(
                    $item, $targetRecordId, $stageVal, false, $cleanNote, $actorUserId, $now
                );
                $params[':rev_at'] = null;
                $this->insertOrUpdateRelationRow($relTable, $params, null);
            } else {
                $this->pdo->prepare(
                    "UPDATE {$relTable} SET `completion_note` = :note, `updated_at` = :now WHERE `id` = :id"
                )->execute([':note' => $cleanNote, ':now' => $now, ':id' => $existing->id]);
            }

            return $this->requireSingleRelation($item->targetModule, $targetRecordId, $item->id, $prefixOverride);
        });
    }

    public function findStageOptionsForModuleField(
        string $targetModule, string $stageField, ?string $prefixOverride = null
    ): array {
        $modTable = $this->resolveTable('core_module_records', $prefixOverride);
        $fldTable = $this->resolveTable('core_field_records', $prefixOverride);
        $valTable = $this->resolveTable('core_picklist_value_records', $prefixOverride);
        $catSelect = SqlTableSchemaHelper::hasColumn($this->pdo, trim($valTable, '`'), 'stage_category')
            ? ', pv.`stage_category`' : '';
        $sql = "SELECT pv.`value`, pv.`label`, pv.`sort_order`, pv.`color`, pv.`icon_class`{$catSelect}"
            . " FROM {$valTable} pv INNER JOIN {$fldTable} f ON f.`picklist_id` = pv.`picklist_id`"
            . " INNER JOIN {$modTable} m ON m.`id` = f.`module_id`"
            . ' WHERE m.`name` = :module AND f.`field_key` = :field_key AND pv.`is_active` = 1'
            . ' ORDER BY pv.`sort_order` ASC, pv.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module' => $targetModule, ':field_key' => $stageField]);

        return array_map(fn(array $row): array => [
            'value' => (string) ($row['value'] ?? ''), 'label' => (string) ($row['label'] ?? ''),
            'sort_order' => (int) ($row['sort_order'] ?? 0),
            'color' => $this->sanitizeColorToken((string) ($row['color'] ?? 'secondary')),
            'icon_class' => $this->sanitizeIconClass((string) ($row['icon_class'] ?? 'bi bi-circle')),
            'stage_category' => (string) ($row['stage_category'] ?? ''),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function findPicklistFieldsForModule(string $targetModule, ?string $prefixOverride = null): array
    {
        $modTable = $this->resolveTable('core_module_records', $prefixOverride);
        $fldTable = $this->resolveTable('core_field_records', $prefixOverride);
        $sql = 'SELECT f.`field_key`, f.`label`, f.`picklist_id`'
            . " FROM {$fldTable} f INNER JOIN {$modTable} m ON m.`id` = f.`module_id`"
            . ' WHERE m.`name` = :module AND f.`uitype_id` = ' . UiTypeId::SingleSelect->value
            . ' AND f.`picklist_id` IS NOT NULL AND f.`field_key` != \'special_access\''
            . ' ORDER BY f.`sort_order` ASC, f.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module' => $targetModule]);

        return array_map(static fn(array $row): array => [
            'field_key' => (string) ($row['field_key'] ?? ''), 'label' => (string) ($row['label'] ?? ''),
            'picklist_id' => (int) ($row['picklist_id'] ?? 0),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function reorderItems(array $items, ?string $prefixOverride = null, ?string $targetModule = null): void
    {
        if ($items === []) {
            return;
        }
        $table = $this->resolveTable(self::TABLE_ITEMS, $prefixOverride);
        $cleanMod = $targetModule !== null ? trim($targetModule) : '';
        $modClause = $cleanMod !== '' ? ' AND `target_module` = :module' : '';
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET `sort_order` = :sort, `stage_value` = COALESCE(:sval, `stage_value`), "
            . "`parent_id` = :parent_id, `updated_at` = :now WHERE `id` = :id{$modClause}"
        );
        $now = gmdate(self::DATETIME_FORMAT);
        $this->runInTransaction(function () use ($stmt, $items, $now, $cleanMod): void {
            $this->executeReorderBatch($stmt, $items, $now, $cleanMod);
        });
    }

    /** @param list<array{id: int, sort_order: int, stage_value?: string, parent_id?: ?int}> $items */
    private function executeReorderBatch(\PDOStatement $stmt, array $items, string $now, string $cleanMod): void
    {
        foreach ($items as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $parentRaw = $entry['parent_id'] ?? null;
            $stageRaw = trim((string) ($entry['stage_value'] ?? ''));
            $params = [
                ':sort' => (int) ($entry['sort_order'] ?? 10), ':sval' => $stageRaw !== '' ? $stageRaw : null,
                ':parent_id' => is_numeric($parentRaw) && (int) $parentRaw > 0 ? (int) $parentRaw : null,
                ':now' => $now, ':id' => $id,
            ];
            if ($cleanMod !== '') {
                $params[':module'] = $cleanMod;
            }
            $stmt->execute($params);
        }
    }

    private function findSingleRelation(
        string $targetModule, int $targetRecordId, int $checklistId, ?string $prefixOverride, bool $forUpdate = false
    ): ?ChecklistRelationRecord {
        $relTable = $this->resolveTable(self::TABLE_RELATIONS, $prefixOverride);
        $usrTable = $this->resolveTable('mod_users_records', $prefixOverride);
        $lock = ($forUpdate && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') ? ' FOR UPDATE' : '';
        $sql = self::SQL_SELECT . self::SELECT_REL_COLUMNS
            . " FROM {$relTable} r LEFT JOIN {$usrTable} cu ON cu.`id` = r.`completed_by`"
            . " LEFT JOIN {$usrTable} ru ON ru.`id` = r.`revoked_by`"
            . ' WHERE r.`target_module` = :module AND r.`target_record_id` = :record_id'
            . " AND r.`checklist_id` = :chk_id LIMIT 1{$lock}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module' => $targetModule, ':record_id' => $targetRecordId, ':chk_id' => $checklistId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ChecklistRelationRecord::fromDatabaseRow($row) : null;
    }

    private function requireSingleRelation(
        string $targetModule, int $targetRecordId, int $checklistId, ?string $prefixOverride
    ): ChecklistRelationRecord {
        return $this->findSingleRelation($targetModule, $targetRecordId, $checklistId, $prefixOverride)
            ?? ChecklistRelationRecord::fromDatabaseRow([
                'target_module' => $targetModule, 'target_record_id' => $targetRecordId, 'checklist_id' => $checklistId,
            ]);
    }

    /** @return array<string, mixed> */
    private function buildInsertParams(
        ChecklistItemDefinition $item, int $targetRecordId, string $stageVal,
        bool $completed, ?string $note, int $actorUserId, string $now
    ): array {
        $status = $completed ? ChecklistRelationRecord::STATUS_COMPLETED : ChecklistRelationRecord::STATUS_REVOKED;

        return [
            ':module' => $item->targetModule, ':record_id' => $targetRecordId, ':chk_id' => $item->id,
            ':status' => $status, ':done' => $completed ? 1 : 0, ':sfield' => $item->stageField, ':sval' => $stageVal,
            ':title' => $item->name, ':weight' => $item->weight, ':note' => $note,
            ':comp_by' => $completed ? $actorUserId : null, ':comp_at' => $completed ? $now : null,
            ':rev_by' => $completed ? null : $actorUserId, ':rev_at' => $completed ? null : $now,
            ':exec_cnt' => $completed ? 1 : 0, ':created' => $now, ':updated' => $now,
        ];
    }

    /** @param array<string, mixed> $params */
    private function insertOrUpdateRelationRow(string $quotedRelTable, array $params, ?bool $completed): void
    {
        $sql = "INSERT INTO {$quotedRelTable} ("
            . '`target_module`, `target_record_id`, `checklist_id`, `execution_status`, `is_completed`, `stage_field`, '
            . '`stage_value`, `item_title_snapshot`, `weight_snapshot`, `completion_note`, `completed_by`, '
            . '`completed_at`, `revoked_by`, `revoked_at`, `execution_count`, `special_access`, `created_at`, '
            . '`updated_at`) VALUES (:module, :record_id, :chk_id, :status, :done, :sfield, :sval, :title, :weight, '
            . ':note, :comp_by, :comp_at, :rev_by, :rev_at, :exec_cnt, 1, :created, :updated)';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $sql .= $completed === null
                ? ' ON DUPLICATE KEY UPDATE `completion_note` = VALUES(`completion_note`),'
                    . ' `updated_at` = VALUES(`updated_at`)'
                : ' ON DUPLICATE KEY UPDATE `execution_status` = VALUES(`execution_status`), `is_completed` ='
                    . ' VALUES(`is_completed`), `completion_note` = VALUES(`completion_note`), `updated_at` ='
                    . ' VALUES(`updated_at`), `special_access` = 1';
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function runInTransaction(\Closure $work): mixed
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) { $this->pdo->beginTransaction(); }
        try {
            $res = $work();
            if ($ownTx) { $this->pdo->commit(); }
            return $res;
        } catch (PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) { $this->pdo->rollBack(); }
            throw $e;
        }
    }

    private function resolveTable(string $suffix, ?string $prefixOverride): string
    {
        $prefix = $prefixOverride !== null && $prefixOverride !== ''
            ? SqlIdentifierValidator::assertWhitelisted($prefixOverride, TierRegistry::prefixes())
            : $this->defaultPrefix;
        return SqlIdentifierValidator::quote($prefix . $suffix);
    }

    private function normalizeNote(?string $note): ?string
    {
        $t = $note !== null ? trim($note) : '';
        return $t !== '' ? mb_substr($t, 0, 500) : null;
    }

    private function sanitizeColorToken(string $raw): string
    {
        return in_array($c = strtolower(trim($raw)), self::ALLOWED_COLORS, true) ? $c : 'secondary';
    }

    private function sanitizeIconClass(string $raw): string
    {
        return preg_match('/^[a-z0-9\s\-_]{1,64}$/i', $c = trim($raw)) === 1 ? $c : 'bi bi-circle';
    }
}
