<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Repository\ModuleProvisioningRepositoryInterface;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlModuleProvisioningRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Closure;
use PDO;
use ReflectionFunction;

/**
 * Handles module administrative permissions, navigation menu registration, DDL privilege routing, and cleanup.
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final readonly class ModuleProvisioningService
{
    private string $tablePrefix;
    private ?PDO $pdo;
    private ModuleProvisioningRepositoryInterface $repository;

    public function __construct(
        PDO|ModuleProvisioningRepositoryInterface $pdo,
        ?string $tablePrefix = null,
        ?MultiDbRouter $router = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $pdo instanceof ModuleProvisioningRepositoryInterface
            ? $pdo
            : new SqlModuleProvisioningRepository($pdo, $this->tablePrefix, $router);
    }

    /**
     * Grants initial administrative permissions for newly created module.
     */
    public function grantInitialPermissions(int $moduleId, string $moduleName = '', int $tierId = 1): void
    {
        $this->repository->grantInitialPermissions($moduleId, $moduleName, $tierId);
    }

    /**
     * Executes a DDL callback with a resolved schema-admin connection (`usr_schema_admin`) when available.
     */
    public function runWithDdlRole(callable $callback): mixed
    {
        $ddlPdo = $this->pdo !== null
            ? (FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo)
            : null;
        $closure = Closure::fromCallable($callback);
        $ref = new ReflectionFunction($closure);

        return ($ref->getNumberOfParameters() > 0 && $ddlPdo !== null) ? $closure($ddlPdo) : $closure();
    }

    /**
     * Grants DML privileges on newly created module tables to the owning tier database user via `usr_schema_admin`.
     */
    public function grantTableDmlToTierUser(string $tableName): void
    {
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return;
        }
        $prefix = TierRegistry::extractTablePrefix(strtolower($tableName));
        $tier = $prefix !== null ? AppTier::tryFromPrefix($prefix) : null;
        if ($tier === null) {
            return;
        }
        $this->repository->grantTableDmlToTierUser($tableName, 'usr_' . $tier->value);
    }

    /**
     * Registers a new navigation menu item in menu records table for the module.
     */
    public function registerNavigationMenuItem(ModuleBasicInfoDto $basic, int $userId): void
    {
        $this->repository->registerNavigationMenuItem($basic, $userId);
    }

    /**
     * Removes all related metadata records for a deleted module.
     */
    public function deleteModuleMetadata(int $moduleId, string $routeUrl, ?string $tableName = null): void
    {
        $this->repository->deleteModuleMetadata($moduleId, $routeUrl, $tableName);
    }
}
