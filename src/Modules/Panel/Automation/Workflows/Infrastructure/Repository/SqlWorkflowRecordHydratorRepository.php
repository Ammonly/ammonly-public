<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRecordHydratorRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation loading non-sensitive record rows for workflow after-update hooks.
 *
 * @package App\Modules\Panel\Automation\Workflows\Infrastructure\Repository
 */
final readonly class SqlWorkflowRecordHydratorRepository implements WorkflowRecordHydratorRepositoryInterface
{
    /** @var list<string> Sensitive credential/secret columns excluded from workflow hydration. */
    private const array EXCLUDED_COLUMNS = [
        'password',
        'password_hash',
        'mfa_secret',
        'mfa_recovery_codes',
        'api_key_hash',
        'token_hash',
        'secret',
        'client_secret',
        'smtp_password',
    ];

    public function __construct(
        private ?PDO $pdo = null
    ) {
    }

    /** {@inheritdoc} */
    public function loadFullRecordRow(string $moduleName, int $recordId): array
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if ($pdo === null || $recordId <= 0) {
            return [];
        }

        try {
            return $this->queryRecordRow($pdo, $moduleName, $recordId);
        } catch (Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /** @return array<string, mixed> */
    private function queryRecordRow(PDO $pdo, string $moduleName, int $recordId): array
    {
        $prefix = SqlIdentifierValidator::assertIdentifier((new TierPrefixResolver())->resolvePrefix());
        $modTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $stmt = $pdo->prepare("SELECT `table_name` FROM {$modTable} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $moduleName]);
        $table = $stmt->fetchColumn();
        if (
            !is_string($table)
            || !str_starts_with($table, $prefix)
            || !SqlIdentifierValidator::isValid($table)
        ) {
            return [];
        }

        $schemaCols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        $cols = array_values(array_filter(
            array_keys($schemaCols),
            static fn(string $col): bool => !in_array(strtolower($col), self::EXCLUDED_COLUMNS, true)
                && SqlIdentifierValidator::isValid($col)
        ));
        if ($cols === []) {
            return [];
        }
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $safeTable = SqlIdentifierValidator::quote($table);
        $saClause = isset($schemaCols['special_access']) ? ' AND `special_access` = 1' : '';
        $rowStmt = $pdo->prepare("SELECT {$colSql} FROM {$safeTable} WHERE `id` = :id{$saClause} LIMIT 1");
        $rowStmt->execute([':id' => $recordId]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }
}
