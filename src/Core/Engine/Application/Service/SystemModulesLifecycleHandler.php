<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\ModuleBuilder\Application\Service\ModuleProvisioningService;
use App\Core\ModuleBuilder\Application\Service\ModuleSchemaPersistenceManager;
use App\Core\ModuleBuilder\Application\Service\PhysicalTableManager;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFilterDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleSectionDto;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Handles normalization and post-create provisioning when a module is created via standard CRUD.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class SystemModulesLifecycleHandler
{
    private const string DEFAULT_ICON = 'bi-box-seam';
    private const string DEFAULT_TIER = 'crm';

    private PhysicalTableManager $tableManager;
    private ModuleSchemaPersistenceManager $schemaManager;
    private ModuleProvisioningService $provisioningService;

    public function __construct(
        private PDO $pdo,
        ?PhysicalTableManager $tableManager = null,
        ?ModuleSchemaPersistenceManager $schemaManager = null,
        ?ModuleProvisioningService $provisioningService = null
    ) {
        $this->tableManager = $tableManager ?? new PhysicalTableManager($this->pdo);
        $this->schemaManager = $schemaManager ?? new ModuleSchemaPersistenceManager($this->pdo);
        $this->provisioningService = $provisioningService ?? new ModuleProvisioningService($this->pdo);
    }

    /**
     * Enriches and normalizes standard CRUD create payload for system_modules.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     * @throws InvalidArgumentException When table_name or table_alias is not a valid SQL identifier.
     */
    public function prepareCreate(array &$data, array $input): void
    {
        $cleanName = $this->resolveCleanModuleName($data, $input);
        $data['name'] = $cleanName;
        $data['label'] = trim((string) ($data['label'] ?? $cleanName));
        $type = strtolower((string) ($data['type'] ?? 'crud'));
        $data['type'] = in_array($type, ['crud', 'dynamic', 'log'], true) ? $type : 'crud';

        [$tier, $tierId, $prefix] = $this->resolveTierMetadata((string) ($data['tier'] ?? self::DEFAULT_TIER));
        $data['tier'] = $tier;
        $data['tier_id'] = $tierId;

        $routeUrl = trim((string) ($data['route_url'] ?? ''));
        $data['route_url'] = $routeUrl !== '' ? ('/' . ltrim($routeUrl, '/')) : ('/' . $cleanName);
        $data['api_endpoint'] = $data['api_endpoint'] ?? "/api/v1/engine/{$cleanName}/list";
        $data['icon_class'] = !empty($data['icon_class']) ? (string) $data['icon_class'] : self::DEFAULT_ICON;
        $data['version'] = !empty($data['version']) ? (string) $data['version'] : '1.0.0';

        $data['table_alias'] = $this->resolveValidatedTableAlias($data, $cleanName);
        $tableName = $this->resolveValidatedTableName($data, $prefix, $cleanName);
        if ($tableName !== null) {
            $data['table_name'] = $tableName;
        } else {
            unset($data['table_name']);
        }
    }

    /**
     * Provisions physical SQL table, baseline section/field/filter, permissions, and menu item after CRUD create.
     *
     * @param int                  $moduleId
     * @param array<string, mixed> $data
     * @param PermissionContext    $context
     * @throws Exception Propagates provisioning failures after logging so callers cannot silently succeed.
     */
    public function handlePostCreate(int $moduleId, array $data, PermissionContext $context): void
    {
        if ($moduleId <= 0) {
            return;
        }

        try {
            $basic = $this->buildBasicInfoDto($data);
            $userId = max(1, $context->actorUserId);

            if ($basic->type !== 'dynamic' && $basic->tableName !== '') {
                $this->provisionPhysicalAndMetadataSchema($moduleId, $basic, $userId, date('Y-m-d H:i:s'));
            }

            $this->provisioningService->grantInitialPermissions($moduleId);
            $this->provisioningService->registerNavigationMenuItem($basic, $userId);
        } catch (Exception $e) {
            error_log('[SystemModulesLifecycleHandler] postCreate error: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $input
     */
    private function resolveCleanModuleName(array $data, array $input): string
    {
        $rawName = (string) ($data['name'] ?? $input['name'] ?? $data['label'] ?? '');
        $cleanName = strtolower((string) preg_replace('/\W/', '_', trim($rawName)));
        $cleanName = trim((string) preg_replace('/_+/', '_', $cleanName), '_');

        return $cleanName !== '' ? $cleanName : ('custom_module_' . random_int(100, 999));
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    private function resolveTierMetadata(string $rawTier): array
    {
        $tier = strtolower(trim($rawTier));

        return match ($tier) {
            'panel'    => ['panel', 1, AppTier::panel()->prefix()],
            'helpdesk' => ['helpdesk', 2, AppTier::helpdesk()->prefix()],
            'shop'     => ['shop', 4, AppTier::shop()->prefix()],
            default    => [self::DEFAULT_TIER, 3, AppTier::crm()->prefix()],
        };
    }

    /** @param array<string, mixed> $data */
    private function resolveValidatedTableAlias(array $data, string $cleanName): string
    {
        $rawAlias = trim((string) ($data['table_alias'] ?? ''));
        $alias = $rawAlias !== '' ? $rawAlias : substr($cleanName, 0, 12);

        return SqlIdentifierValidator::assertIdentifier($alias, 'table_alias');
    }

    /** @param array<string, mixed> $data */
    private function resolveValidatedTableName(array $data, string $prefix, string $cleanName): ?string
    {
        $rawTableName = trim((string) ($data['table_name'] ?? ''));
        if ($rawTableName !== '') {
            SqlIdentifierValidator::assertIdentifier($rawTableName, 'table_name');
        }
        if (($data['type'] ?? 'crud') === 'dynamic') {
            if ($rawTableName !== '') {
                throw new InvalidArgumentException('Dynamic modules must not declare a physical table_name.');
            }
            return null;
        }

        $canonical = $this->deriveCanonicalModuleTableName($prefix, $cleanName);
        if ($rawTableName !== '' && $rawTableName !== $canonical) {
            throw new InvalidArgumentException(sprintf(
                'Custom table_name "%s" is forbidden; expected canonical "%s".',
                $rawTableName,
                $canonical
            ));
        }
        if ($this->tableManager->tableExists($canonical)) {
            throw new InvalidArgumentException(sprintf(
                'Target table "%s" already exists and cannot be adopted by a new module.',
                $canonical
            ));
        }

        return $canonical;
    }

    private function deriveCanonicalModuleTableName(string $prefix, string $cleanName): string
    {
        $maxSlugLen = 64 - strlen("{$prefix}mod__records");
        $slug = trim(substr($cleanName, 0, $maxSlugLen), '_') ?: 'mod';

        return SqlIdentifierValidator::assertIdentifier("{$prefix}mod_{$slug}_records", 'table_name');
    }

    /** @param array<string, mixed> $data */
    private function buildBasicInfoDto(array $data): ModuleBasicInfoDto
    {
        $name = (string) ($data['name'] ?? '');
        $tableName = trim((string) ($data['table_name'] ?? ''));
        $tableAlias = trim((string) ($data['table_alias'] ?? substr($name, 0, 12)));

        if ($tableName !== '') {
            SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        }
        if ($tableAlias !== '') {
            SqlIdentifierValidator::assertIdentifier($tableAlias, 'table_alias');
        }

        return new ModuleBasicInfoDto(
            name: $name,
            label: (string) ($data['label'] ?? $name),
            type: (string) ($data['type'] ?? 'crud'),
            routeUrl: (string) ($data['route_url'] ?? "/{$name}"),
            tableName: $tableName,
            tableAlias: $tableAlias,
            iconClass: (string) ($data['icon_class'] ?? self::DEFAULT_ICON),
            tier: (string) ($data['tier'] ?? self::DEFAULT_TIER)
        );
    }

    private function provisionPhysicalAndMetadataSchema(
        int $moduleId,
        ModuleBasicInfoDto $basic,
        int $userId,
        string $now
    ): void {
        $defaultSection = new ModuleSectionDto(
            name: 'basic_info',
            label: 'Basic Information',
            iconClass: 'bi-info-circle',
            sortOrder: 10,
            isDefault: true
        );
        $defaultField = new ModuleFieldDto(
            fieldKey: 'name',
            label: 'Name',
            uitypeName: 'string_input',
            sectionName: 'basic_info',
            sqlType: 'VARCHAR(255)',
            isMandatory: true
        );
        $defaultFilter = new ModuleFilterDto(
            name: 'all_records',
            label: 'All records',
            visibleFields: ['name'],
            isDefault: true
        );
        $definition = new ModuleDefinitionDto(
            basicInfo: $basic,
            sections: [$defaultSection],
            fields: [$defaultField],
            filters: [$defaultFilter]
        );

        $tableName = $basic->tableName;
        [, , $expectedPrefix] = $this->resolveTierMetadata($basic->tier);
        $expectedCanonical = $this->deriveCanonicalModuleTableName($expectedPrefix, $basic->name);
        if ($tableName !== $expectedCanonical) {
            throw new InvalidArgumentException(sprintf(
                'Module table "%s" does not match canonical tier table "%s".',
                $tableName,
                $expectedCanonical
            ));
        }
        if ($this->tableManager->tableExists($tableName)) {
            throw new InvalidArgumentException(sprintf(
                'Target table "%s" already exists and cannot be adopted by a new module.',
                $tableName
            ));
        }
        $this->provisioningService->runWithDdlRole(function () use ($definition): void {
            $this->tableManager->createTable($definition);
        });
        $this->provisioningService->grantTableDmlToTierUser($tableName);
        $secMap = $this->schemaManager->insertSections($moduleId, [$defaultSection], $userId, $now);
        $this->schemaManager->insertFields($moduleId, [$defaultField], $secMap, $basic->tableAlias, $userId, $now);
        $this->schemaManager->insertFilters($moduleId, [$defaultFilter], $userId, $now);
    }
}
