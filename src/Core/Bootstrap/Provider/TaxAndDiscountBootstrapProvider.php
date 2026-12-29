<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Panel\Finance\Taxes\Config\TaxAndDiscountBootstrapProvider as ModuleTaxAndDiscountBootstrapProvider;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Core adapter forwarding to modular TaxAndDiscountBootstrapProvider in Modules/Tenant/Tax/Config.
 *
 * @package App\Core\Bootstrap\Provider
 */
final readonly class TaxAndDiscountBootstrapProvider
{
    private ModuleTaxAndDiscountBootstrapProvider $delegate;

    public function __construct(
        Psr17Factory $psr17Factory
    ) {
        $this->delegate = new ModuleTaxAndDiscountBootstrapProvider($psr17Factory);
    }

    /**
     * @return array{
     *     apis: array<string, object>,
     *     tax_web: TaxSettingsWebController,
     *     tax_htmx: TaxHtmxController
     * }
     */
    public function initializeTaxControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        return $this->delegate->initializeTaxControllers($pdo, $prefix, $sec, $instanceContextManager, $userPdo);
    }

    /**
     * @return array{
     *     apis: array<string, object>,
     *     discount_web: DiscountSettingsWebController,
     *     discount_htmx: DiscountHtmxController
     * }
     */
    public function initializeDiscountControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        return $this->delegate->initializeDiscountControllers($pdo, $prefix, $sec, $instanceContextManager, $userPdo);
    }
}
