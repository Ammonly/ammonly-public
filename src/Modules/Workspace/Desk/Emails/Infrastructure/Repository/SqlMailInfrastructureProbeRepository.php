<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailInfrastructureProbeRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation for mail cron schema probes, system SMTP server resolution, and AAD credential rebinding.
 */
final readonly class SqlMailInfrastructureProbeRepository implements MailInfrastructureProbeRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function hasTierTable(string $tableName): bool
    {
        try {
            return SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
        } catch (Exception $e) {
            error_log('[SqlMailInfrastructureProbeRepository] hasTierTable check failed: ' . $e->getMessage());
            return false;
        }
    }

    public function findDefaultActiveSmtpRow(string $prefix): ?array
    {
        $table = SqlIdentifierValidator::quote($prefix . 'mod_mail_smtp_records');
        $sql = 'SELECT `id`, `host`, `port`, `security`, `username`, `password`, `from_email`, `from_name` '
            . "FROM {$table} WHERE `status` = 'active' AND `special_access` = 1 "
            . 'ORDER BY `is_default` DESC, `id` ASC LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $row = false;
            if ($stmt !== false) {
                $stmt->execute([]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!is_array($row) || !isset($row['host']) || trim((string) $row['host']) === '') {
                return null;
            }

            return $row;
        } catch (Exception $e) {
            error_log('[SqlMailInfrastructureProbeRepository] findDefaultActiveSmtpRow notice: ' . $e->getMessage());
            return null;
        }
    }

    public function rebindRecordSecretColumns(
        string $tableName,
        int $recordId,
        array $candidateColumns,
        callable $valueRebinder,
    ): void {
        $existingCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $cols = $existingCols !== []
            ? array_values(array_intersect($candidateColumns, array_keys($existingCols)))
            : $candidateColumns;
        if ($cols === []) {
            return;
        }

        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $selectCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM {$quotedTable} WHERE `id` = :id");
        if ($stmt === false || !$stmt->execute([':id' => $recordId])) {
            return;
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }

        $updates = [];
        $params = [':id' => $recordId];
        foreach ($cols as $idx => $col) {
            $raw = (string) ($row[$col] ?? '');
            $rebound = $raw !== '' ? $valueRebinder($raw) : null;
            if ($rebound !== null && $rebound !== $raw) {
                $param = ':c' . $idx;
                $updates[] = SqlIdentifierValidator::quote($col) . ' = ' . $param;
                $params[$param] = $rebound;
            }
        }
        if ($updates !== []) {
            $upd = $this->pdo->prepare("UPDATE {$quotedTable} SET " . implode(', ', $updates) . ' WHERE `id` = :id');
            if ($upd !== false) {
                $upd->execute($params);
            }
        }
    }
}
