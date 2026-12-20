<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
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
     * Reads the allowlisted security/ownership columns of a record through the central security-row reader.
     *
     * @return array<string, mixed>|null
     */
    public function fetchSafeSecurityRow(ModuleMetadata $module, int $recordId): ?array
    {
        return (new RecordSecurityRowReader())->fetch($this->pdo, $module->tableName, $recordId);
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
            || !TierAccessPolicy::hasCompanyIsolationForContext($context)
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
