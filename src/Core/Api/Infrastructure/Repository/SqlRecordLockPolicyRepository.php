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
        [$selPkName, $joinPk] = $this->buildOptionalPicklistJoin($tablePrefix, 'f.`picklist_id`');
        $qf = SqlIdentifierValidator::quote($fTbl);
        $qm = SqlIdentifierValidator::quote($mTbl);

        try {
            $stmt = $this->pdo->prepare(
                "SELECT f.`field_key`, f.`picklist_id`{$selExempt}{$selPkName} FROM {$qf} f "
                . "INNER JOIN {$qm} m ON m.`id` = f.`module_id`{$joinPk} WHERE LOWER(m.`name`) = :mod"
            );
            $stmt->execute([':mod' => strtolower(trim($moduleName))]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $this->accumulateModuleLockRows($rows, $hasExemptCol, $meta);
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
        $hasMeta = isset($vCols['meta_json']) ? ', v.`meta_json`' : '';
        [$selPkName, $joinPk] = $this->buildOptionalPicklistJoin($tablePrefix, 'v.`picklist_id`');

        try {
            $stmt = $this->pdo->prepare(
                'SELECT v.`value`, v.`locks_record_edit`, v.`is_lock_irreversible`, '
                . 'v.`required_transition_action`, v.`unlock_action`, '
                . "v.`lock_exempt_fields_json`{$hasMeta}{$selPkName} FROM {$qv} v{$joinPk} "
                . 'WHERE v.`picklist_id` = :pid'
            );
            $stmt->execute([':pid' => $picklistId]);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlRecordLockPolicyRepository] picklist query error: ' . $e->getMessage());

            return [];
        }
    }

    /** @return array{0: string, 1: string} */
    private function buildOptionalPicklistJoin(string $tablePrefix, string $fkExpr): array
    {
        $pTbl = $tablePrefix . 'core_picklist_records';
        $pCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $pTbl);
        if (!isset($pCols['id'], $pCols['name'])) {
            return ['', ''];
        }
        $qp = SqlIdentifierValidator::quote($pTbl);

        return [', p.`name` AS `picklist_name`', " LEFT JOIN {$qp} p ON p.`id` = {$fkExpr}"];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{
     *     picklist_fields: array<string, array{picklist_id: int, picklist_name: string}>,
     *     editable_when_locked: array<string, bool>
     * } $meta
     */
    private function accumulateModuleLockRows(array $rows, bool $hasExemptCol, array &$meta): void
    {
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
                $pkName = trim((string) ($row['picklist_name'] ?? ''));
                $meta['picklist_fields'][$key] = [
                    'picklist_id' => $pid,
                    'picklist_name' => $pkName !== '' ? $pkName : $key,
                ];
            }
        }
    }
}
