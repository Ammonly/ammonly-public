<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Tax\EcTedbVatRatesClient;
use App\Modules\Panel\Finance\Taxes\Application\Service\EuOssVatRateSyncService;
use App\Modules\Panel\Finance\Taxes\Application\Service\TaxApplicationService;
use App\Modules\Panel\Finance\Taxes\Application\Task\SyncEuOssVatRatesTask;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxGroupRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxRateRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxRuleRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxSettingsRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Service\TaxDeterminationMatrix;
use App\Modules\Panel\Finance\Taxes\Domain\Service\TaxEngine;
use App\Modules\Panel\Finance\Taxes\Infrastructure\Repository\SqlEuOssVatRateMatrixRepository;
use App\Modules\Panel\Finance\Taxes\Infrastructure\Repository\SqlTaxGroupRepository;
use App\Modules\Panel\Finance\Taxes\Infrastructure\Repository\SqlTaxRateRepository;
use App\Modules\Panel\Finance\Taxes\Infrastructure\Repository\SqlTaxRuleRepository;
use App\Modules\Panel\Finance\Taxes\Infrastructure\Repository\SqlTaxSettingsRepository;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxCalculateApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxGroupsApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxRatesApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxRulesApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Service provider for Tax domain module dependency injection bindings.
 *
 * @package App\Modules\Platform\Tax\Config
 */
final class TaxModuleServiceProvider
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return [
            TaxRateRepositoryInterface::class => static fn(PDO $pdo): TaxRateRepositoryInterface
                => new SqlTaxRateRepository($pdo),

            SqlTaxRateRepository::class => static fn(PDO $pdo): SqlTaxRateRepository
                => new SqlTaxRateRepository($pdo),

            TaxGroupRepositoryInterface::class => static fn(ContainerInterface $c): TaxGroupRepositoryInterface
                => new SqlTaxGroupRepository(
                    $c->get(PDO::class),
                    $c->get(TaxRateRepositoryInterface::class)
                ),

            SqlTaxGroupRepository::class => static fn(ContainerInterface $c): SqlTaxGroupRepository
                => new SqlTaxGroupRepository(
                    $c->get(PDO::class),
                    $c->get(TaxRateRepositoryInterface::class)
                ),

            TaxRuleRepositoryInterface::class => static fn(ContainerInterface $c): TaxRuleRepositoryInterface
                => new SqlTaxRuleRepository(
                    $c->get(PDO::class),
                    $c->get(TaxRateRepositoryInterface::class)
                ),

            SqlTaxRuleRepository::class => static fn(ContainerInterface $c): SqlTaxRuleRepository
                => new SqlTaxRuleRepository(
                    $c->get(PDO::class),
                    $c->get(TaxRateRepositoryInterface::class)
                ),

            TaxSettingsRepositoryInterface::class => static fn(PDO $pdo): TaxSettingsRepositoryInterface
                => new SqlTaxSettingsRepository($pdo),

            SqlTaxSettingsRepository::class => static fn(PDO $pdo): SqlTaxSettingsRepository
                => new SqlTaxSettingsRepository($pdo),

            TaxEngine::class => static fn(): TaxEngine => new TaxEngine(),

            TaxDeterminationMatrix::class => static fn(): TaxDeterminationMatrix => new TaxDeterminationMatrix(),

            TaxApplicationService::class => static fn(ContainerInterface $c): TaxApplicationService
                => new TaxApplicationService(
                    $c->get(TaxRateRepositoryInterface::class),
                    $c->get(TaxGroupRepositoryInterface::class),
                    $c->get(TaxRuleRepositoryInterface::class),
                    $c->get(TaxEngine::class),
                    $c->get(TaxDeterminationMatrix::class),
                    self::resolveOptional($c, TaxSettingsRepositoryInterface::class)
                ),

            TaxRatesApiController::class => static fn(ContainerInterface $c): TaxRatesApiController
                => new TaxRatesApiController(
                    $c->get(TaxApplicationService::class),
                    $c->get(Psr17Factory::class),
                    null,
                    self::resolveOptional($c, PermissionGuard::class)
                ),

            TaxGroupsApiController::class => static fn(ContainerInterface $c): TaxGroupsApiController
                => new TaxGroupsApiController(
                    $c->get(TaxApplicationService::class),
                    $c->get(Psr17Factory::class),
                    self::resolveOptional($c, PermissionGuard::class)
                ),

            TaxRulesApiController::class => static fn(ContainerInterface $c): TaxRulesApiController
                => new TaxRulesApiController(
                    $c->get(TaxApplicationService::class),
                    $c->get(Psr17Factory::class),
                    self::resolveOptional($c, PermissionGuard::class)
                ),

            TaxCalculateApiController::class => static fn(ContainerInterface $c): TaxCalculateApiController
                => new TaxCalculateApiController(
                    $c->get(TaxApplicationService::class),
                    $c->get(Psr17Factory::class),
                    self::resolveOptional($c, PermissionGuard::class)
                ),

            TaxHtmxController::class => static fn(ContainerInterface $c): TaxHtmxController
                => new TaxHtmxController(
                    $c->get(TaxApplicationService::class),
                    $c->get(TwigEnvironment::class),
                    $c->get(Psr17Factory::class),
                    self::resolveOptional($c, PermissionGuard::class),
                    self::resolveOptional($c, SessionInterface::class)
                ),

            TaxSettingsWebController::class => static fn(ContainerInterface $c): TaxSettingsWebController
                => new TaxSettingsWebController(
                    $c->get(TaxApplicationService::class),
                    $c->get(TwigEnvironment::class),
                    $c->get(Psr17Factory::class),
                    self::resolveOptional($c, InstanceContextManagerInterface::class),
                    self::resolveOptional($c, PermissionGuard::class),
                    self::resolveOptional($c, SessionInterface::class)
                ),

            SqlEuOssVatRateMatrixRepository::class => static fn(PDO $pdo): SqlEuOssVatRateMatrixRepository
                => new SqlEuOssVatRateMatrixRepository($pdo),

            EuOssVatRateSyncService::class => static fn(ContainerInterface $c): EuOssVatRateSyncService
                => new EuOssVatRateSyncService(
                    new EcTedbVatRatesClient(pdo: $c->get(PDO::class)),
                    $c->get(SqlEuOssVatRateMatrixRepository::class)
                ),

            SyncEuOssVatRatesTask::class => static fn(PDO $pdo): SyncEuOssVatRatesTask
                => new SyncEuOssVatRatesTask($pdo),
        ];
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T|null
     */
    private static function resolveOptional(ContainerInterface $c, string $id): ?object
    {
        return $c->has($id) ? $c->get($id) : null;
    }
}
