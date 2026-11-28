<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use Exception;
use PDO;

/**
 * Enforces CBAC module view permissions and record-level ownership scopes
 * for Webmail CRM association detection, linking, and persistence hydration.
 */
final readonly class EmailAssociationRecordAuthorizer
{
    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
        private PermissionGuard $permissionGuard,
    ) {
    }

    public function canViewRelation(string $module, PermissionContext $context): bool
    {
        return $this->permissionGuard->canView($context, $module, $module);
    }

    /**
     * @param array<string, mixed>|null $entity
     * @return array<string, mixed>|null
     */
    public function filterScopedEntity(?array $entity, string $module, PermissionContext $context): ?array
    {
        if ($entity === null || empty($entity['id'])) {
            return null;
        }

        $table = $this->tablePrefix . "mod_{$module}_records";
        $moduleMeta = (new ModuleMetadataHydrator())->hydrateFromRow([
            'id'          => 0,
            'type'        => 'crud',
            'name'        => $module,
            'label'       => ucfirst($module),
            'table_name'  => $table,
            'table_alias' => 'r',
        ]);
        if (!$this->permissionGuard->shouldApplyOwnerScope($moduleMeta, $context)) {
            return $entity;
        }

        return $this->canAccessTargetRecord($module, (int) $entity['id'], $context) ? $entity : null;
    }

    public function canAccessTargetRecord(string $module, int $recordId, PermissionContext $context): bool
    {
        if (
            $recordId <= 0
            || preg_match('/^[a-z0-9_]+$/', $module) !== 1
            || !$this->canViewRelation($module, $context)
        ) {
            return false;
        }

        $allowed = false;
        $table = $this->tablePrefix . "mod_{$module}_records";
        try {
            $selectCols = $this->buildTargetSelectColumns($table);
            $quotedTable = SqlIdentifierValidator::quote($table);
            $stmt = $this->pdo->prepare(
                "SELECT {$selectCols} FROM {$quotedTable} "
                . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
            );
            $stmt->execute([':id' => $recordId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $allowed = $this->permissionGuard->canRecord($context, $row + ['module_name' => $module], 'read');
            }
        } catch (Exception $e) {
            error_log('[EmailAssociationRecordAuthorizer] Target record check failed: ' . $e->getMessage());
        }

        return $allowed;
    }

    private function buildTargetSelectColumns(string $table): string
    {
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $selected = ['id', 'owner', 'special_access'];
        foreach (['owner_type', 'co_owners', 'company_id'] as $optionalCol) {
            if (isset($schemaCols[$optionalCol])) {
                $selected[] = $optionalCol;
            }
        }

        return implode(', ', array_map(SqlIdentifierValidator::quote(...), $selected));
    }
}
