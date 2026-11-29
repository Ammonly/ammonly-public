<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Validates and normalizes module definitions, identity locks, table names, and tier resolution.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ModuleDefinitionValidator
{
    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
        private PhysicalTableManager $tableManager,
    ) {
    }

    /**
     * Validates and normalizes a module definition prior to creation.
     */
    public function normalizeAndValidateCreateDefinition(ModuleDefinitionDto $definition): ModuleDefinitionDto
    {
        $basic = $definition->basicInfo;
        $safeSlug = ModuleBasicInfoDto::sanitizeSlug($basic->name);
        if (trim($basic->name) === '' || trim($basic->label) === '' || !SqlIdentifierValidator::isValid($safeSlug)) {
            throw new InvalidArgumentException('Valid module machine name and label are required.');
        }
        if (str_starts_with(strtolower($basic->name), 'system_')) {
            throw new ModuleBuilderException("Cannot create reserved system module: {$basic->name}");
        }

        $resolvedTable = $this->resolveAndValidateCreateTableName($basic, $safeSlug);
        $this->assertModuleAndTableDoNotExist($basic->name, $resolvedTable);
        foreach ($definition->fields as $field) {
            $field->validateIdentifiers($this->tablePrefix);
        }

        return new ModuleDefinitionDto(
            basicInfo: $basic->withIdentity($safeSlug, $resolvedTable),
            sections: $definition->sections,
            fields: $definition->fields,
            filters: $definition->filters,
            relations: $definition->relations,
            id: $definition->id
        );
    }

    /**
     * Loads an existing module record, blocks protected/table tampering, and returns a locked DTO.
     */
    public function loadLockedDefinitionForUpdate(
        int $moduleId,
        ModuleDefinitionDto $definition,
    ): ModuleDefinitionDto {
        $chk = $this->pdo->prepare(
            "SELECT id, name, table_name FROM {$this->tablePrefix}core_module_records WHERE id = :id LIMIT 1"
        );
        $chk->execute([':id' => $moduleId]);
        $existing = $chk->fetch(PDO::FETCH_ASSOC);
        $chk->closeCursor();
        if ($existing === false) {
            throw new ModuleBuilderException("Module ID {$moduleId} does not exist.");
        }

        $existingName = (string) ($existing['name'] ?? '');
        $existingTable = (string) ($existing['table_name'] ?? '');
        if ($this->isProtectedCoreModule($existingName, $existingTable)) {
            throw new ModuleBuilderException("Cannot modify protected core module: {$existingName}");
        }

        $requestedTable = trim($definition->basicInfo->tableName);
        if ($existingTable !== '' && $requestedTable !== '' && $requestedTable !== $existingTable) {
            throw new ModuleBuilderException(
                "Cannot change physical table_name of existing module {$existingName}."
            );
        }

        foreach ($definition->fields as $field) {
            $field->validateIdentifiers($this->tablePrefix);
        }

        $lockedName = $existingName !== '' ? $existingName : $definition->basicInfo->name;

        return new ModuleDefinitionDto(
            basicInfo: $definition->basicInfo->withIdentity($lockedName, $existingTable),
            sections: $definition->sections,
            fields: $definition->fields,
            filters: $definition->filters,
            relations: $definition->relations
        );
    }

    /**
     * Loads an existing module record and verifies it can be safely deleted.
     *
     * @return array{id: int, type: string, name: string, table_name: string, route_url: string, tier: string}
     */
    public function loadValidatedModuleForDelete(int $moduleId): array
    {
        $chk = $this->pdo->prepare(
            "SELECT id, type, name, table_name, route_url, tier "
            . "FROM {$this->tablePrefix}core_module_records WHERE id = :id LIMIT 1"
        );
        $chk->execute([':id' => $moduleId]);
        $mod = $chk->fetch(PDO::FETCH_ASSOC);
        $chk->closeCursor();
        if ($mod === false) {
            throw new ModuleBuilderException("Module ID {$moduleId} does not exist.");
        }

        $modName = (string) ($mod['name'] ?? '');
        $tableName = (string) ($mod['table_name'] ?? '');
        if ($this->isProtectedCoreModule($modName, $tableName)) {
            throw new ModuleBuilderException("Cannot delete protected core module: {$modName}");
        }

        return [
            'id'         => (int) $mod['id'],
            'type'       => strtolower(trim((string) ($mod['type'] ?? ''))),
            'name'       => $modName,
            'table_name' => $tableName,
            'route_url'  => (string) ($mod['route_url'] ?? ''),
            'tier'       => strtolower(trim((string) ($mod['tier'] ?? ''))),
        ];
    }

    /**
     * Checks whether another module still points to the same physical table.
     */
    public function isTableReferencedByAnotherModule(string $tableName, int $deletedModuleId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}core_module_records WHERE table_name = :tbl AND id != :id"
        );
        $stmt->execute([':tbl' => $tableName, ':id' => $deletedModuleId]);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $count > 0;
    }

    /**
     * Dynamically resolves the active AppTier from table prefix, declared tier, or service prefix.
     */
    public function resolveActiveTier(string $tableName, string $declaredTier = ''): AppTier
    {
        $fromTable = $this->tryTierFromTableName($tableName);
        if ($fromTable !== null) {
            return $fromTable;
        }

        $cleanDeclared = strtolower(trim($declaredTier));
        if ($cleanDeclared !== '') {
            $canonical = AppTier::tryFrom($cleanDeclared);
            if ($canonical !== null) {
                return $canonical;
            }
        }

        return AppTier::tryFromPrefix(strtolower($this->tablePrefix))
            ?? AppTier::tryFromProfile($cleanDeclared)
            ?? AppTier::from('crm');
    }

    private function tryTierFromTableName(string $tableName): ?AppTier
    {
        $prefix = TierRegistry::extractTablePrefix(strtolower($tableName));

        return $prefix !== null ? AppTier::tryFromPrefix($prefix) : null;
    }

    private function isProtectedCoreModule(string $name, string $tableName): bool
    {
        return str_starts_with($name, 'system_')
            || ($tableName !== '' && preg_match('/^(?:[a-z]+_core_|system_)/i', $tableName) === 1);
    }

    private function resolveAndValidateCreateTableName(ModuleBasicInfoDto $basic, string $safeSlug): string
    {
        $rawTable = trim($basic->tableName);
        $canonical = ModuleBasicInfoDto::buildDynamicTableName($this->tablePrefix, $safeSlug);
        $resolved = ($rawTable === '' || $rawTable === $basic->name) ? $canonical : $rawTable;

        $this->assertValidCreateTableConstraints($basic, $resolved, $canonical);

        return $resolved;
    }

    private function assertValidCreateTableConstraints(
        ModuleBasicInfoDto $basic,
        string $tableName,
        string $canonical
    ): void {
        if (
            !SqlIdentifierValidator::isValid($tableName)
            || preg_match('/^(?:[a-z]+_core_|system_)/i', $tableName) === 1
            || str_contains(strtolower($tableName), '_core_')
        ) {
            throw new ModuleBuilderException("Forbidden or invalid module table_name: {$tableName}");
        }
        if (strlen($tableName) > PhysicalTableDdlBuilder::MAX_BASE_TABLE_NAME_LENGTH) {
            throw new ModuleBuilderException(sprintf(
                'Module table_name "%s" exceeds maximum length of %d characters.',
                $tableName,
                PhysicalTableDdlBuilder::MAX_BASE_TABLE_NAME_LENGTH
            ));
        }
        $detectedPrefix = TierRegistry::extractTablePrefix($tableName)
            ?? (preg_match('/^(a_)/i', $tableName) === 1 ? 'a_' : null);
        if ($detectedPrefix !== null && $detectedPrefix !== strtolower($this->tablePrefix)) {
            throw new ModuleBuilderException("Cross-tier table_name '{$tableName}' is forbidden.");
        }
        if (strtolower($basic->type) === 'dynamic' && $tableName !== $canonical) {
            throw new ModuleBuilderException("Dynamic module table_name must match '{$canonical}'.");
        }
        if (!str_starts_with(strtolower($tableName), strtolower($this->tablePrefix . 'mod_'))) {
            throw new ModuleBuilderException("Module table_name must start with '{$this->tablePrefix}mod_'.");
        }
    }

    private function assertModuleAndTableDoNotExist(string $moduleName, string $tableName): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}core_module_records WHERE name = :name OR table_name = :tbl"
        );
        $stmt->execute([':name' => $moduleName, ':tbl' => $tableName]);
        $existsInCatalog = (int) $stmt->fetchColumn() > 0;
        $stmt->closeCursor();
        if ($existsInCatalog || $this->tableManager->getExistingColumnNames($tableName) !== []) {
            throw new ModuleBuilderException("Module '{$moduleName}' or table '{$tableName}' already exists.");
        }
    }
}
