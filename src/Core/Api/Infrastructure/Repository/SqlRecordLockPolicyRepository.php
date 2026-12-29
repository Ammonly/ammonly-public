<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Repository\RecordLockPolicyRepositoryInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * SQL implementation loading declarative record-lock field exemptions and picklist option lock rows.
 */
final readonly class SqlRecordLockPolicyRepository implements RecordLockPolicyRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function isRealDriver(): bool
    {
        return SqlModuleCatalogReader::isRealDriver($this->pdo);
    }

    public function fetchModuleLockMeta(string $tablePrefix, string $moduleName): array
    {
        $meta = ['picklist_fields' => [], 'editable_when_locked' => []];
        $fTbl = $tablePrefix . 'core_field_records';
        $mTbl = $tablePrefix . 'core_module_records';
        $fCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fTbl);
        $mCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $mTbl);
        if (!isset($fCols['module_id'], $fCols['field_key'], $fCols['picklist_id'], $mCols['id'], $mCols['name'])) {
            return $meta;
        }
        $hasExemptCol = isset($fCols['is_editable_when_locked']);
        $selExempt = $hasExemptCol ? ', f.`is_editable_when_locked`' : '';
        $qf = SqlIdentifierValidator::quote($fTbl);
        $qm = SqlIdentifierValidator::quote($mTbl);

        try {
            $stmt = $this->pdo->prepare(
                "SELECT f.`field_key`, f.`picklist_id`{$selExempt} FROM {$qf} f "
                . "INNER JOIN {$qm} m ON m.`id` = f.`module_id` WHERE LOWER(m.`name`) = :mod"
            );
            $stmt->execute([':mod' => strtolower(trim($moduleName))]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $key = (string) ($row['field_key'] ?? '');
                if ($key === '') {
                    continue;
                }
                if ($hasExemptCol && !empty($row['is_editable_when_locked'])) {
                    $meta['editable_when_locked'][$key] = true;
                }
                $pid = (int) ($row['picklist_id'] ?? 0);
                if ($pid > 0 && $key !== 'special_access') {
                    $meta['picklist_fields'][$key] = ['picklist_id' => $pid, 'picklist_name' => $key];
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordLockPolicyRepository] meta query error: ' . $e->getMessage());
        }

        return $meta;
    }

    public function fetchPicklistPolicyRows(string $tablePrefix, int $picklistId): array
    {
        $vTbl = $tablePrefix . 'core_picklist_value_records';
        $vCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $vTbl);
        if (!isset($vCols['picklist_id'], $vCols['value'], $vCols['locks_record_edit'])) {
            return [];
        }
        $qv = SqlIdentifierValidator::quote($vTbl);
        $hasMeta = isset($vCols['meta_json']) ? ', `meta_json`' : '';

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `value`, `locks_record_edit`, `is_lock_irreversible`, `required_transition_action`, "
                . "`unlock_action`, `lock_exempt_fields_json`{$hasMeta} FROM {$qv} WHERE `picklist_id` = :pid"
            );
            $stmt->execute([':pid' => $picklistId]);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlRecordLockPolicyRepository] picklist query error: ' . $e->getMessage());

            return [];
        }
    }
}
