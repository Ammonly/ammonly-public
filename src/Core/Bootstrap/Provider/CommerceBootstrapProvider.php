<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Workspace\Catalog\Products\Config\CommerceBootstrapProvider as ModuleCommerceBootstrapProvider;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Core adapter forwarding to modular CommerceBootstrapProvider in Modules/User/Products/Config.
 *
 * @package App\Core\Bootstrap\Provider
 */
final readonly class CommerceBootstrapProvider
{
    private ModuleCommerceBootstrapProvider $delegate;

    public function __construct(
        Psr17Factory $psr17Factory
    ) {
        $this->delegate = new ModuleCommerceBootstrapProvider($psr17Factory);
    }

    /**
     * @param array{
     *     instanceContextManager?: ?InstanceContextManagerInterface,
     *     userPdo?: ?PDO,
     *     remoteGateway?: ?\App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface
     * } $options
     * @return array<string, mixed>
     */
    public function registerAll(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        MetadataRepositoryInterface $metadataRepo,
        UniversalCrudServiceInterface $crudService,
        PermissionContextFactory $contextFactory,
        array $options = []
    ): array {
        return $this->delegate->registerAll(
            $pdo,
            $prefix,
            $sec,
            $metadataRepo,
            $crudService,
            $contextFactory,
            $options
        );
    }

    /**
     * @return array{
     *     apis: array<string, object>,
     *     tax_web: \App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController,
     *     tax_htmx: \App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController
     * }
     */
    public function initializeTaxControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        return $this->delegate->initializeTaxControllers(
            $pdo,
            $prefix,
            $sec,
            $instanceContextManager,
            $userPdo
        );
    }

    /**
     * @return array{
     *     apis: array<string, object>,
     *     discount_web: \App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController,
     *     discount_htmx: \App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController
     * }
     */
    public function initializeDiscountControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        return $this->delegate->initializeDiscountControllers(
            $pdo,
            $prefix,
            $sec,
            $instanceContextManager,
            $userPdo
        );
    }
}
