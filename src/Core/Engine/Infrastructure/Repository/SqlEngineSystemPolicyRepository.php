<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\EngineSystemPolicyRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL implementation of `EngineSystemPolicyRepositoryInterface`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlEngineSystemPolicyRepository implements EngineSystemPolicyRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function findUserLoginIdentifierById(string $usersTable, int $userId): ?string
    {
        try {
            $quoted = SqlIdentifierValidator::quote($usersTable);
            $stmt = $this->pdo->prepare("SELECT `username`, `email` FROM {$quoted} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $login = (string) ($row['username'] ?: ($row['email'] ?? ''));

            return $login !== '' ? $login : null;
        } catch (PDOException $e) {
            error_log('[AccountLockoutLifecycleHandler] User lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function findUserIdByLoginIdentifier(string $usersTable, string $identifier): ?int
    {
        try {
            $quoted = SqlIdentifierValidator::quote($usersTable);
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM {$quoted} WHERE `username` = :u OR `email` = :e LIMIT 1"
            );
            $stmt->execute([':u' => $identifier, ':e' => $identifier]);
            $resolvedId = $stmt->fetchColumn();

            return ($resolvedId !== false && (int) $resolvedId > 0) ? (int) $resolvedId : null;
        } catch (PDOException $e) {
            error_log('[AccountLockoutLifecycleHandler] User lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function findModuleAvatarTarget(string $modulesTable, string $prefix, int $moduleId): ?array
    {
        try {
            $modTable = SqlIdentifierValidator::quote($modulesTable);
            $stmt = $this->pdo->prepare("SELECT `table_name`, `name` FROM {$modTable} WHERE `id` = :mid LIMIT 1");
            $stmt->execute([':mid' => $moduleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $tbl = is_array($row) ? (string) ($row['table_name'] ?? '') : '';
            $mod = is_array($row) ? (string) ($row['name'] ?? '') : '';
            $matchesTier = $tbl !== ''
                && SqlIdentifierValidator::isValid($tbl)
                && str_starts_with(strtolower($tbl), strtolower($prefix));
            if ($matchesTier) {
                return [$tbl, $mod !== '' ? $mod : 'users'];
            }
        } catch (Exception $e) {
            error_log('[AvatarCatalogService] resolveTables error: ' . $e->getMessage());
        }

        return null;
    }

    /** {@inheritdoc} */
    public function fetchDistinctTakenAvatars(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

            return array_values(array_filter($rows, static fn(mixed $v): bool => is_string($v) && $v !== ''));
        } catch (Exception $e) {
            error_log('[AvatarCatalogService] fetchTaken error: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function findOtherActiveExchangeRateDriver(string $integrationsTable, int $excludeId): ?string
    {
        try {
            $quotedTable = SqlIdentifierValidator::quote($integrationsTable);
            $stmt = $this->pdo->prepare(
                "SELECT `driver` FROM {$quotedTable} "
                . "WHERE `driver` IN ('nbp_rates_a', 'ecb_rates') "
                . "AND `status` = 'active' AND `special_access` = 1 "
                . 'AND `id` <> :id LIMIT 1'
            );
            $stmt->execute([':id' => $excludeId]);
            $otherDriver = $stmt->fetchColumn();

            return (is_string($otherDriver) && $otherDriver !== '') ? $otherDriver : null;
        } catch (PDOException $e) {
            error_log('[IntegrationLifecyclePolicyGuard] ' . $e->getMessage());

            return null;
        }
    }

    /** {@inheritdoc} */
    public function fetchActivePicklistLevels(
        string $picklistsTable,
        string $valuesTable,
        string $picklistName,
    ): array {
        try {
            $pk = SqlIdentifierValidator::quote($picklistsTable);
            $val = SqlIdentifierValidator::quote($valuesTable);
            $where = $picklistName === 'module_tier' ? '(p.`id` = 191 OR p.`name` = :name)' : 'p.`name` = :name';
            $stmt = $this->pdo->prepare(
                "SELECT v.`value`, v.`label`, v.`color`, v.`icon_class` AS `icon` FROM {$pk} p "
                . "JOIN {$val} v ON v.`picklist_id` = p.`id` WHERE {$where} AND v.`is_active` = 1 "
                . 'AND v.`is_pending_delete` = 0 ORDER BY v.`sort_order` ASC'
            );
            if ($stmt === false) {
                return [];
            }
            $stmt->execute([':name' => $picklistName]);

            /** @var list<array{value: string, label: string, color: ?string, icon: ?string}> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }
}
