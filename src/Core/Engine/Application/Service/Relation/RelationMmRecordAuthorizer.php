<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Fail-closed record and module authorizer for M:M relation operations.
 *
 * Enforces CBAC, cross-tier boundaries, Helpdesk company isolation, active lifecycle
 * (`special_access = 1`), and safe security-column projection without credential leakage.
 *
 * @package App\Core\Engine\Application\Service\Relation
 */
final readonly class RelationMmRecordAuthorizer
{
    /** @var list<string> */
    private const array SAFE_SECURITY_COLUMNS = [
        'id',
        'owner',
        'owner_type',
        'created_by',
        'co_owners',
        'shared_with',
        'company_id',
        'special_access',
        'record_status',
        'is_system',
        'is_superuser',
    ];

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $guard = null,
    ) {
    }

    public function hasGuard(): bool
    {
        return $this->guard !== null;
    }

    public function hasValidRelationContext(
        ModuleMetadata $sourceModule,
        ModuleMetadata $targetModule,
        ?RelationMmMetadata $relation,
        ?PermissionContext $context,
    ): bool {
        if (
            $this->guard === null
            || $relation === null
            || $relation->intermediateTable === ''
            || $sourceModule->tableName === ''
            || $targetModule->tableName === ''
            || $context === null
            || !$context->isAuthenticated()
        ) {
            return false;
        }

        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($sourceModule->name, $context);
            CrossTierBoundaryGuard::assertModuleTierBoundary($targetModule->name, $context);
        } catch (PermissionDeniedException) {
            return false;
        }

        return $this->guard->canReadModule($sourceModule, $context)
            && $this->guard->canReadModule($targetModule, $context);
    }

    public function canAccessRecord(
        ModuleMetadata $module,
        int $recordId,
        ?PermissionContext $context,
        string $operation = 'read',
    ): bool {
        if ($recordId <= 0 || $this->guard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }

        $row = $this->fetchSafeSecurityRow($module, $recordId);

        return $row !== null && $this->canAccessRecordRow($module, $row, $context, $operation);
    }

    /** @param array<string, mixed> $row */
    public function canAccessRecordRow(
        ModuleMetadata $module,
        array $row,
        ?PermissionContext $context,
        string $operation = 'read',
    ): bool {
        if (
            $this->guard === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->guard->canReadModule($module, $context)
            || !$this->isActiveRecordRow($row)
            || !$this->matchesHelpdeskCompanyScope($module, $row, $context)
        ) {
            return false;
        }

        return $this->guard->canRecord($context, $row + ['module_name' => $module->name], $operation);
    }

    /**
     * Fetches strictly allowlisted security/ownership columns for a record (never `SELECT *`).
     *
     * @return array<string, mixed>|null
     */
    public function fetchSafeSecurityRow(ModuleMetadata $module, int $recordId): ?array
    {
        if (
            $recordId <= 0
            || $module->tableName === ''
            || preg_match('/[\r\n]/', $module->tableName) === 1
            || !SqlIdentifierValidator::isValid($module->tableName)
        ) {
            return null;
        }

        $physicalCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $module->tableName);
        $allowedCols = array_values(array_filter(
            self::SAFE_SECURITY_COLUMNS,
            static fn(string $col): bool => isset($physicalCols[$col])
        ));
        if ($allowedCols === []) {
            $allowedCols = ['id'];
        }

        $quotedCols = array_map(
            static fn(string $col): string => SqlIdentifierValidator::quote($col),
            $allowedCols
        );
        $sql = sprintf(
            'SELECT %s FROM %s WHERE `id` = :id LIMIT 1',
            implode(', ', $quotedCols),
            SqlIdentifierValidator::quote($module->tableName)
        );
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->execute([':id' => $recordId]);
        $fetched = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($fetched) ? $fetched : null;
    }

    /** @param array<string, mixed> $row */
    private function isActiveRecordRow(array $row): bool
    {
        if (array_key_exists('special_access', $row)) {
            return (int) $row['special_access'] === 1;
        }
        if (array_key_exists('record_status', $row)) {
            return (int) $row['record_status'] === 1;
        }

        return true;
    }

    /** @param array<string, mixed> $row */
    private function matchesHelpdeskCompanyScope(
        ModuleMetadata $module,
        array $row,
        PermissionContext $context,
    ): bool {
        if (
            $this->guard === null
            || $context->actorTierId !== 2
            || $this->guard->canView($context, 'all_companies', $module->name)
        ) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }

        return !array_key_exists('company_id', $row) || (int) $row['company_id'] === $context->actorCompanyId;
    }
}
