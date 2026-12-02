<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Fail-closed CBAC and record-level BOLA access policy for TagCatalogService.
 *
 * Validates tier table prefixes, verifies module/tag-catalog capabilities via PermissionGuard,
 * and enforces record ownership, Helpdesk company isolation, and lifecycle checks.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class TagCatalogServiceAccessPolicy
{
    public const array ALLOWED_PREFIXES = ['p_', 'h_', 'c_', 's_'];

    /** @return list<string> */
    public static function allowedPrefixes(): array
    {
        return TierRegistry::prefixes();
    }

    private const array RECORD_SECURITY_COLUMNS = [
        'id',
        'owner',
        'owner_type',
        'co_owners',
        'shared_with',
        'created_by',
        'company_id',
        'special_access',
        'is_superuser',
    ];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        string $tablePrefix,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        if (!TierRegistry::isValidPrefix((string) ($tablePrefix))) {
            throw new InvalidArgumentException('Invalid table prefix for tag catalog service.');
        }
        $this->tablePrefix = $tablePrefix;
    }

    /**
     * Asserts catalog-level CBAC capability and fails closed when unauthorized or unauthenticated.
     *
     * @throws PermissionDeniedException When context is missing/unauthenticated or capability is denied.
     */
    public function assertCatalogAccess(
        ?PermissionContext $context,
        string $operation,
        ?string $moduleName = null,
    ): PermissionContext {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Tag catalog authorization context is required.');
        }

        $guard = $this->permissionGuard;
        $allowed = match ($operation) {
            'read_group' => $guard->canView($context, 'system_tags')
                || $guard->canView($context, 'tags')
                || ($moduleName !== null && $guard->canView($context, 'module', $moduleName)),
            'read_module' => $guard->canView($context, 'system_tags')
                || ($moduleName !== null && $guard->canView($context, 'module', $moduleName)),
            'create_tag' => $guard->canAction($context, 'create', 'system_tags')
                || ($moduleName !== null && (
                    $guard->canAction($context, 'edit', $moduleName)
                    || $guard->canAction($context, 'create', $moduleName)
                )),
            'edit_catalog' => $guard->canAction($context, 'edit', 'system_tags'),
            'delete_catalog' => $guard->canAction($context, 'delete', 'system_tags'),
            default => false,
        };

        if (!$allowed) {
            throw new PermissionDeniedException('Insufficient permissions for tag catalog operation.');
        }

        return $context;
    }

    /**
     * Asserts module CBAC and record-level BOLA (including Helpdesk company_id and special_access)
     * before reading or syncing tags on a target record.
     *
     * @throws PermissionDeniedException When actor cannot access the target record.
     */
    public function assertRecordAccess(
        ?PermissionContext $context,
        int $moduleId,
        int $recordId,
        string $operation,
    ): PermissionContext {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            throw new PermissionDeniedException('Tag record authorization context is required.');
        }

        $module = $this->resolveModuleMetadata($moduleId);
        if ($module === null || $recordId <= 0 || !$this->isTableInActiveTier($module['table_name'])) {
            throw new PermissionDeniedException('Target module or record is not accessible.');
        }

        $modName = $module['name'];
        $hasModulePerm = $operation === 'read'
            ? $this->permissionGuard->canView($context, 'module', $modName)
            : ($this->permissionGuard->canAction($context, 'edit', $modName)
                || $this->permissionGuard->canAction($context, 'create', $modName));
        if (!$hasModulePerm) {
            throw new PermissionDeniedException("Insufficient module permission for tags on '{$modName}'.");
        }

        $row = $this->fetchTargetRecordSecurityRow($module['table_name'], $recordId);
        if ($row === null) {
            throw new PermissionDeniedException('Target record was not found or is inaccessible.');
        }

        $this->assertLifecycleAndTenantScope($context, $modName, $row);
        $row['module_name'] = $modName;
        $row['tier_id'] = TierRegistry::findByPrefix($this->tablePrefix)->id
            ?? AppTier::fromPrefix($this->tablePrefix)->tierId();

        if (!$this->permissionGuard->canRecord($context, $row, $operation)) {
            throw new PermissionDeniedException("Record-level tag access denied on '{$modName}'.");
        }

        return $context;
    }

    /** @return array{name: string, label: string, table_name: string}|null */
    public function resolveModuleMetadata(int $moduleId): ?array
    {
        $row = $moduleId > 0 ? $this->fetchModuleMetadataRow($moduleId) : null;
        if ($row === null) {
            return null;
        }

        $name = trim((string) ($row['name'] ?? ''));
        $label = trim((string) ($row['label'] ?? ''));
        $tableName = trim((string) ($row['table_name'] ?? ''));

        return [
            'name'       => $name !== '' ? $name : "mod_{$moduleId}",
            'label'      => $label !== '' ? $label : "Module #{$moduleId}",
            'table_name' => $tableName,
        ];
    }

    /** @return array<string, mixed>|null */
    private function fetchModuleMetadataRow(int $moduleId): ?array
    {
        $modTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `name`, `label`, `table_name` FROM {$modTable} WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $moduleId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[TagCatalogServiceAccessPolicy] resolveModuleMetadata failed: ' . $e->getMessage());

            return null;
        }
    }

    public function resolveGroupModuleName(int $groupId): ?string
    {
        if ($groupId <= 0) {
            return null;
        }

        $grpTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_tag_records');
        try {
            $stmt = $this->pdo->prepare("SELECT `module_id` FROM {$grpTable} WHERE `id` = :gid LIMIT 1");
            $stmt->execute([':gid' => $groupId]);
            $moduleId = (int) ($stmt->fetchColumn() ?: 0);
        } catch (PDOException $e) {
            error_log('[TagCatalogServiceAccessPolicy] resolveGroupModuleName failed: ' . $e->getMessage());

            return null;
        }

        return $moduleId > 0 ? ($this->resolveModuleMetadata($moduleId)['name'] ?? null) : null;
    }

    private function isTableInActiveTier(string $tableName): bool
    {
        return $tableName !== ''
            && SqlIdentifierValidator::isValid($tableName)
            && str_starts_with(strtolower($tableName), strtolower($this->tablePrefix));
    }

    /** @return array<string, mixed>|null */
    private function fetchTargetRecordSecurityRow(string $tableName, int $recordId): ?array
    {
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $selectedCols = [];
        foreach (self::RECORD_SECURITY_COLUMNS as $col) {
            if (isset($tableCols[$col])) {
                $selectedCols[] = SqlIdentifierValidator::quote($col);
            }
        }
        if ($selectedCols === []) {
            $selectedCols = ['`id`'];
        }

        $quotedTable = SqlIdentifierValidator::quote($tableName);
        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . implode(', ', $selectedCols) . " FROM {$quotedTable} WHERE `id` = :rid LIMIT 1"
            );
            $stmt->execute([':rid' => $recordId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[TagCatalogServiceAccessPolicy] fetchTargetRecordSecurityRow failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed> $row */
    private function assertLifecycleAndTenantScope(
        PermissionContext $context,
        string $modName,
        array $row,
    ): void {
        if (
            array_key_exists('special_access', $row)
            && (int) $row['special_access'] !== 1
            && !($this->permissionGuard?->canView($context, 'hidden_record', $modName) ?? false)
        ) {
            throw new PermissionDeniedException('Cannot access tags on inactive or restricted record.');
        }

        if (
            $context->actorTierId !== AppTier::from('helpdesk')->tierId()
            || ($this->permissionGuard?->canView($context, 'all_companies', $modName) ?? false)
        ) {
            return;
        }

        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            throw new PermissionDeniedException('Helpdesk company scope is required for record tag access.');
        }

        $fallbackCompanyId = $modName === 'companies' ? (int) ($row['id'] ?? 0) : 0;
        $rowCompanyId = array_key_exists('company_id', $row)
            ? (int) ($row['company_id'] ?? 0)
            : $fallbackCompanyId;
        if ($rowCompanyId !== $context->actorCompanyId) {
            throw new PermissionDeniedException('Cross-company Helpdesk tag access is forbidden.');
        }
    }
}
