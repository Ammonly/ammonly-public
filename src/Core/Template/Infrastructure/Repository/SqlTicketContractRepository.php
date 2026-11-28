<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * SQL Repository for resolving service contract SLA metadata for ticket templates.
 *
 * @package App\Core\Template\Infrastructure\Repository
 */
final readonly class SqlTicketContractRepository
{
    private const array ALLOWED_CONTRACT_COLUMNS = [
        'id',
        'company_id',
        'contract_no',
        'subject',
        'name',
        'sla_level',
        'support_hours',
        'included_hours_per_month',
        'used_hours_current_cycle',
        'special_access',
    ];

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findActiveContractForTicket(int $contractId, int $companyId): ?array
    {
        if ($this->pdo === null || ($contractId <= 0 && $companyId <= 0)) {
            return null;
        }

        try {
            return $this->queryContractRow($this->pdo, $contractId, $companyId);
        } catch (Exception $e) {
            error_log('[SqlTicketContractRepository] findActiveContractForTicket notice: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function queryContractRow(PDO $pdo, int $contractId, int $companyId): ?array
    {
        $table = $this->tablePrefix . 'mod_contracts_records';
        $safeTable = SqlIdentifierValidator::quote($table);
        $tableCols = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table));
        $selected = array_values(array_intersect(self::ALLOWED_CONTRACT_COLUMNS, $tableCols));
        if ($selected === []) {
            return null;
        }

        $colSql = '`' . implode('`, `', $selected) . '`';
        if ($contractId > 0) {
            $where = '`id` = :id AND `special_access` = 1';
            $params = [':id' => $contractId];
            if ($companyId > 0) {
                $where .= ' AND `company_id` = :cid';
                $params[':cid'] = $companyId;
            }
            $stmt = $pdo->prepare("SELECT {$colSql} FROM {$safeTable} WHERE {$where} LIMIT 1");
            $stmt->execute($params);
        } else {
            $stmt = $pdo->prepare(
                "SELECT {$colSql} FROM {$safeTable} WHERE `company_id` = :cid AND `special_access` = 1 "
                . 'ORDER BY `id` DESC LIMIT 1'
            );
            $stmt->execute([':cid' => $companyId]);
        }

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
