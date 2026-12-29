<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Repository\ModuleMenuRegistrationRepositoryInterface;
use App\Core\Module\Domain\Repository\ModuleRegistrationRepositoryInterface;
use App\Core\Module\Infrastructure\Repository\SqlModuleRegistrationRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Service responsible for automatically registering modules, menus, and prefixes in system database.
 */
readonly class ModuleRegistrar
{
    private string $tablePrefix;
    private ModuleRegistrationRepositoryInterface $repository;
    private ?ModuleMenuRegistrar $menuRegistrar;

    public function __construct(
        PDO|ModuleRegistrationRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?ModuleMenuRegistrationRepositoryInterface $menuRepository = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
        $this->repository = $pdo instanceof ModuleRegistrationRepositoryInterface
            ? $pdo
            : new SqlModuleRegistrationRepository($pdo, $this->tablePrefix);
        $this->menuRegistrar = ($menuRepository !== null || $pdo instanceof PDO)
            ? new ModuleMenuRegistrar($menuRepository ?? $pdo, $this->tablePrefix)
            : null;
    }

    /** Registers or updates a CRUD module and its associated navigation and prefix sequences. */
    public function registerModule(
        CrudModuleManifestInterface $manifest,
        int $userId = 1,
        bool $isExtension = false,
    ): int {
        $moduleId = $this->upsertModuleRecord($manifest, $userId, $isExtension);
        if (!empty($manifest->getMenu())) {
            $this->upsertMenuRecord($manifest, $userId);
        }
        if (!empty($manifest->getPrefix())) {
            $this->upsertPrefixRecord($moduleId, $manifest->getPrefix(), $userId);
        }
        if (!empty($manifest->getSettings())) {
            $this->upsertSettings($manifest->getSettings(), $userId);
        }
        if (!empty($manifest->getActions())) {
            $this->upsertActions($moduleId, $manifest->getActions(), $userId);
        }
        if (!empty($manifest->getParameterSchema())) {
            $this->upsertParameterSchema($moduleId, $manifest->getParameterSchema(), $userId);
        }

        return $moduleId;
    }

    /** Upserts record into core_module_records. */
    public function upsertModuleRecord(
        CrudModuleManifestInterface $manifest,
        int $userId = 1,
        bool $isExtension = false,
    ): int {
        $resolvedTier = AppTier::tryFromProfile($manifest->getTier()) ?? AppTier::controlPlane();
        $moduleType = $this->resolveNormalizedModuleType($manifest->getType());
        $resolvedTable = $this->resolveNormalizedModuleTable($manifest->getTableName(), $resolvedTier);
        if ($resolvedTable !== null && $resolvedTable !== '') {
            $resolvedTable = SqlIdentifierValidator::assertIdentifier($resolvedTable, 'table_name');
        }

        return $this->repository->upsertModuleRecord(
            $manifest,
            $moduleType,
            $resolvedTable,
            $resolvedTier->profileName(),
            $resolvedTier->tierId(),
            $userId,
            $isExtension
        );
    }

    /** Auto-provisions parent menu group if needed and registers module menu item. */
    public function upsertMenuRecord(CrudModuleManifestInterface $manifest, int $userId = 1): void
    {
        $this->menuRegistrar?->upsertMenuRecord($manifest, $userId);
    }

    /** @param array<string, mixed> $prefixConfig */
    public function upsertPrefixRecord(int $moduleId, array $prefixConfig, int $userId = 1): void
    {
        $this->repository->upsertPrefixRecord($moduleId, $prefixConfig, $userId);
    }

    /** @param array<string, mixed> $settings */
    public function upsertSettings(array $settings, int $userId = 1): void
    {
        $this->repository->upsertSettings($settings, $userId);
    }

    /** @param list<array<string, mixed>> $actions */
    public function upsertActions(int $moduleId, array $actions, int $userId = 1): void
    {
        $this->repository->upsertActions($moduleId, $actions, $userId);
    }

    /** @param array<string, array<string, mixed>> $parameterSchema */
    public function upsertParameterSchema(int $moduleId, array $parameterSchema, int $userId = 1): void
    {
        $this->repository->upsertParameterSchema($moduleId, $parameterSchema, $userId);
    }

    private function resolveNormalizedModuleType(string $rawType): string
    {
        return match (strtolower(trim($rawType))) {
            'dynamic', 'checkout', 'catalog' => 'dynamic',
            'log' => 'log',
            default => 'crud',
        };
    }

    private function resolveNormalizedModuleTable(?string $rawTable, AppTier $resolvedTier): ?string
    {
        if ($rawTable === null || $resolvedTier->isControlPlane()) {
            return $rawTable;
        }

        return TierRegistry::replaceTablePrefix($rawTable, $resolvedTier->prefix());
    }
}
