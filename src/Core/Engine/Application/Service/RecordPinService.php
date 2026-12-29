<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionStateRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionStateRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Manages shared record pin flags (`is_pinned` column) with fail-closed CBAC/BOLA,
 * Helpdesk company isolation, active lifecycle enforcement, and atomic SQL toggles.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordPinService
{
    private ?PDO $pdo;
    private EngineRecordCompanionStateRepositoryInterface $repository;

    public function __construct(
        PDO|EngineRecordCompanionStateRepositoryInterface $pdo,
        private ?PermissionGuard $guard = null,
        ?EngineRecordCompanionStateRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $repository
            ?? ($pdo instanceof EngineRecordCompanionStateRepositoryInterface
                ? $pdo
                : new SqlEngineRecordCompanionStateRepository($pdo));
    }

    /**
     * Atomically toggles pinned state for an authorized active record.
     *
     * @throws InvalidArgumentException When table identifier is invalid.
     * @throws PermissionDeniedException When guard/context is missing, unauthenticated, or unauthorized.
     */
    public function togglePin(
        string $tableName,
        int $recordId,
        ?PermissionContext $context = null,
        ?string $moduleName = null,
    ): bool {
        $quotedTable = $this->quoteSafeTable($tableName);
        if ($recordId <= 0) {
            throw new PermissionDeniedException('Invalid record identifier for pin toggle.');
        }

        $effectiveModule = $this->resolveModuleName($tableName, $moduleName);
        $row = $this->authorizeRecordAccess($tableName, $recordId, $context, $effectiveModule, 'edit');
        /** @var PermissionContext $context */

        return $this->executeAtomicToggle($quotedTable, $recordId, $row, $context, $effectiveModule);
    }

    /**
     * Checks whether an authorized active record is pinned.
     *
     * Fails closed (returns false) when guard/context is missing, unauthenticated, or unauthorized.
     *
     * @throws InvalidArgumentException When table identifier is invalid.
     */
    public function isPinned(
        string $tableName,
        int $recordId,
        ?PermissionContext $context = null,
        ?string $moduleName = null,
    ): bool {
        $this->quoteSafeTable($tableName);
        if ($recordId <= 0 || $this->guard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }

        try {
            $effectiveModule = $this->resolveModuleName($tableName, $moduleName);
            $row = $this->authorizeRecordAccess($tableName, $recordId, $context, $effectiveModule, 'read');

            return (int) ($row['is_pinned'] ?? 0) === 1;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /**
     * Checks if the table possesses an `is_pinned` column.
     */
    public function hasPinnedColumn(string $tableName): bool
    {
        if (
            $this->pdo === null
            || preg_match('/[\r\n]/', $tableName) === 1
            || !SqlIdentifierValidator::isValid($tableName)
        ) {
            return false;
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'is_pinned');
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    private function authorizeRecordAccess(
        string $tableName,
        int $recordId,
        ?PermissionContext $context,
        string $effectiveModule,
        string $operation,
    ): array {
        if ($this->guard === null || $context === null || !$context->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication and permission guard are required for pin operations.');
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($effectiveModule, $context);
        $this->assertTableTierBoundary($tableName, $context);

        if (!$this->guard->canView($context, $effectiveModule)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $effectiveModule));
        }

        $row = $this->fetchSecurityRow($tableName, $recordId);
        if ($row === null || !$this->isActiveRecord($row)) {
            throw new PermissionDeniedException('Target record is unavailable or cannot be modified.');
        }

        $this->assertHelpdeskCompanyIsolation($row, $context, $effectiveModule);

        if (!$this->guard->canRecord($context, $row + ['module_name' => $effectiveModule], $operation)) {
            throw new PermissionDeniedException('Insufficient record permission for pin operation.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function executeAtomicToggle(
        string $quotedTable,
        int $recordId,
        array $row,
        PermissionContext $context,
        string $effectiveModule,
    ): bool {
        [$whereSql, $params] = $this->buildAtomicToggleWhere($recordId, $row, $context, $effectiveModule);
        $newState = $this->repository->toggleRecordPin($quotedTable, $recordId, $whereSql, $params);
        if ($newState === null) {
            throw new PermissionDeniedException('Target record pin state could not be toggled.');
        }

        return $newState;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildAtomicToggleWhere(
        int $recordId,
        array $row,
        PermissionContext $context,
        string $effectiveModule,
    ): array {
        $whereClauses = ['`id` = :id'];
        $params = [':id' => $recordId];

        if (array_key_exists('special_access', $row)) {
            $whereClauses[] = '`special_access` = 1';
        } elseif (array_key_exists('record_status', $row)) {
            $whereClauses[] = '`record_status` = 1';
        }

        if (
            $this->guard !== null
            && TierAccessPolicy::hasCompanyIsolationForContext($context)
            && !$this->guard->canView($context, 'all_companies', $effectiveModule)
            && array_key_exists('company_id', $row)
            && $context->actorCompanyId !== null
        ) {
            $whereClauses[] = '`company_id` = :company_id';
            $params[':company_id'] = $context->actorCompanyId;
        }

        return [implode(' AND ', $whereClauses), $params];
    }

    /** @return array<string, mixed>|null */
    private function fetchSecurityRow(string $tableName, int $recordId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        return (new RecordSecurityRowReader())->fetch($this->pdo, $tableName, $recordId, ['is_pinned']);
    }

    /** @param array<string, mixed> $row */
    private function isActiveRecord(array $row): bool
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
    private function assertHelpdeskCompanyIsolation(
        array $row,
        PermissionContext $context,
        string $effectiveModule,
    ): void {
        if (
            $this->guard === null
            || !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->guard->canView($context, 'all_companies', $effectiveModule)
        ) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            throw new PermissionDeniedException('Helpdesk company scope is required.');
        }
        if (array_key_exists('company_id', $row) && (int) $row['company_id'] !== $context->actorCompanyId) {
            throw new PermissionDeniedException('Cross-company record pin access is forbidden.');
        }
    }

    private function assertTableTierBoundary(string $tableName, PermissionContext $context): void
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier === null) {
            throw new PermissionDeniedException('Invalid actor tier context.');
        }
        if ($actorTier->isControlPlane()) {
            return;
        }
        $tblPrefix = TierRegistry::extractTablePrefix($tableName);
        if ($tblPrefix !== null && $tblPrefix !== $actorTier->prefix()) {
            throw new PermissionDeniedException('Cross-tier table access is forbidden.');
        }
    }

    private function resolveModuleName(string $tableName, ?string $moduleName): string
    {
        if ($moduleName !== null && trim($moduleName) !== '') {
            return trim($moduleName);
        }
        $prefix = TierRegistry::extractTablePrefix($tableName);
        $rest = $prefix !== null ? substr($tableName, strlen($prefix)) : $tableName;
        $stripped = preg_replace('/^(?:mod|core)_/', '', $rest) ?? $rest;

        return preg_replace('/_records$/', '', $stripped) ?? $stripped;
    }

    private function quoteSafeTable(string $tableName): string
    {
        if (preg_match('/[\r\n]/', $tableName) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid table identifier "%s".', $tableName));
        }

        return SqlIdentifierValidator::quote($tableName);
    }
}
