<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Modules\Panel\Finance\Discounts\Application\Service\DiscountApplicationService;
use App\Modules\Panel\Finance\Discounts\Infrastructure\Repository\SqlDiscountRepository;
use App\Modules\Panel\Finance\Discounts\Presentation\Api\DiscountRatesApiController;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Panel\Finance\Taxes\Application\Service\TaxApplicationService;
use App\Modules\Panel\Finance\Taxes\Domain\Service\TaxDeterminationMatrix;
use App\Modules\Panel\Finance\Taxes\Domain\Service\TaxEngine;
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

/**
 * Modular Bootstrap provider for Tax and Discount configuration and API endpoints.
 *
 * @package App\Modules\Platform\Tax\Config
 */
final readonly class TaxAndDiscountBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory
    ) {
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
        $rateRepo = new SqlTaxRateRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $groupRepo = new SqlTaxGroupRepository($pdo, $rateRepo, $prefix, $instanceContextManager, $userPdo);
        $ruleRepo = new SqlTaxRuleRepository($pdo, $rateRepo, $prefix, $instanceContextManager, $userPdo);

        $taxEngine = new TaxEngine();
        $matrix = new TaxDeterminationMatrix();
        $settingsRepo = new SqlTaxSettingsRepository($userPdo ?? $pdo, $prefix);
        $taxService = new TaxApplicationService($rateRepo, $groupRepo, $ruleRepo, $taxEngine, $matrix, $settingsRepo);

        $guard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $session = isset($sec->session) ? $sec->session : null;

        $taxSettingsWeb = new TaxSettingsWebController(
            $taxService,
            $sec->twig,
            $this->psr17Factory,
            $instanceContextManager,
            $guard,
            $session
        );
        $taxHtmx = new TaxHtmxController($taxService, $sec->twig, $this->psr17Factory, $guard, $session);

        $ratesApi = new TaxRatesApiController($taxService, $this->psr17Factory, null, $guard);
        $groupsApi = new TaxGroupsApiController($taxService, $this->psr17Factory, $guard);
        $rulesApi = new TaxRulesApiController($taxService, $this->psr17Factory, $guard);
        $calcApi = new TaxCalculateApiController($taxService, $this->psr17Factory, $guard);

        return [
            'apis' => [
                'tax_rates' => $ratesApi,
                'tax_groups' => $groupsApi,
                'tax_rules' => $rulesApi,
                'tax_calculate' => $calcApi,
            ],
            'tax_web' => $taxSettingsWeb,
            'tax_htmx' => $taxHtmx,
        ];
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
        $discountRepo = new SqlDiscountRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $discountService = new DiscountApplicationService($discountRepo);

        $guard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $session = isset($sec->session) ? $sec->session : null;

        $discountWeb = new DiscountSettingsWebController(
            $discountService,
            $sec->twig,
            $this->psr17Factory,
            $instanceContextManager,
            $sec->activeProfile->name,
            $guard,
            $session
        );
        $discountHtmx = new DiscountHtmxController(
            $discountService,
            $sec->twig,
            $this->psr17Factory,
            $guard,
            $session
        );
        $discountApi = new DiscountRatesApiController($discountService, $this->psr17Factory, $guard);

        return [
            'apis' => [
                'discounts' => $discountApi,
            ],
            'discount_web' => $discountWeb,
            'discount_htmx' => $discountHtmx,
        ];
    }
}
