<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfEntityRecordRepositoryInterface;
use Exception;
use PDO;

/**
 * PDO-backed repository for PDF actor verification, module record security reads, and canvas signature updates.
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Repository
 */
final readonly class SqlPdfEntityRecordRepository implements PdfEntityRecordRepositoryInterface
{
    private ?string $defaultPrefix;
    private RecordSecurityRowReader $securityReader;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?RecordSecurityRowReader $securityReader = null,
    ) {
        $this->defaultPrefix = $tablePrefix !== null ? SqlIdentifierValidator::assertIdentifier($tablePrefix) : null;
        $this->securityReader = $securityReader ?? new RecordSecurityRowReader();
    }

    /** {@inheritdoc} */
    public function hasUsersTable(): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $this->resolvePrefix() . 'mod_users_records');
    }

    /** {@inheritdoc} */
    public function hasProfilePermissionsSchema(): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $this->resolvePrefix() . 'core_profile_modules');
    }

    /** {@inheritdoc} */
    public function findActiveUserRow(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $usersTable = $this->resolvePrefix() . 'mod_users_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $usersTable)) {
            return null;
        }
        $cols = '`id`, `is_superuser`, `profile_id`, `access_id`, `special_access`';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'company_id')) {
            $cols .= ', `company_id`';
        }
        $quoted = SqlIdentifierValidator::quote($usersTable);
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$quoted} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (is_array($row) && (int) ($row['special_access'] ?? 0) === 1) ? $row : null;
    }

    /** {@inheritdoc} */
    public function hasModuleTable(string $moduleName, ?string $prefixOverride = null): bool
    {
        $table = $this->resolveModuleTable($moduleName, $prefixOverride);

        return SqlIdentifierValidator::isValid($table) && SqlTableSchemaHelper::tableExists($this->pdo, $table);
    }

    /** {@inheritdoc} */
    public function hasSignatureColumn(string $moduleName, ?string $prefixOverride = null): bool
    {
        $table = $this->resolveModuleTable($moduleName, $prefixOverride);
        if (!SqlIdentifierValidator::isValid($table)) {
            return false;
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'signature_data');
    }

    /** {@inheritdoc} */
    public function findAvailableModuleSecurityRow(
        string $moduleName,
        int $recordId,
        ?string $prefixOverride = null,
    ): ?array {
        $table = $this->resolveModuleTable($moduleName, $prefixOverride);
        if ($recordId <= 0 || !SqlIdentifierValidator::isValid($table)) {
            return null;
        }
        $row = $this->securityReader->fetch($this->pdo, $table, $recordId, ['is_shared']);

        return (is_array($row) && (int) ($row['special_access'] ?? 1) === 1) ? $row : null;
    }

    /** {@inheritdoc} */
    public function updateModuleRecordSignature(
        string $moduleName,
        int $recordId,
        string $signatureData,
        ?string $prefixOverride = null,
    ): bool {
        $table = $this->resolveModuleTable($moduleName, $prefixOverride);
        if ($recordId <= 0 || !SqlIdentifierValidator::isValid($table)) {
            return false;
        }
        try {
            $quotedTable = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET `signature_data` = :sig WHERE `id` = :id AND `special_access` = 1"
            );

            return $stmt->execute([':sig' => $signatureData, ':id' => $recordId]);
        } catch (Exception $e) {
            error_log('[SqlPdfEntityRecordRepository] updateModuleRecordSignature error: ' . $e->getMessage());

            return false;
        }
    }

    private function resolvePrefix(?string $moduleName = null, ?string $prefixOverride = null): string
    {
        if ($prefixOverride !== null && $prefixOverride !== '') {
            return SqlIdentifierValidator::assertIdentifier($prefixOverride);
        }
        if ($this->defaultPrefix !== null) {
            return $this->defaultPrefix;
        }

        return SqlIdentifierValidator::assertIdentifier((new TierPrefixResolver())->resolvePrefix($moduleName));
    }

    private function resolveModuleTable(string $moduleName, ?string $prefixOverride = null): string
    {
        return $this->resolvePrefix($moduleName, $prefixOverride) . 'mod_' . $moduleName . '_records';
    }
}
