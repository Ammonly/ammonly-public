<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterCustomerPreferenceService;
use App\Modules\Shop\Privacy\Application\Service\ShopPrivacyStateService;
use App\Modules\Shop\Privacy\Infrastructure\Repository\SqlShopPrivacyRepository;
use App\Modules\Shop\Privacy\Presentation\Web\ShopCustomerPrivacyWebController;
use App\Modules\Shop\Privacy\Presentation\Web\ShopGuestPrivacyWebController;
use App\Modules\Shop\Privacy\Presentation\Web\ShopPrivacyHttpResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\ArrayLoader;
use Yiisoft\Session\SessionInterface;

/**
 * Composition assembler wiring Tier 4 Shop Guest & Customer privacy controllers and state service.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final class ShopPrivacyAssembler
{
    /**
     * @param array{
     *     catalog: ShopCatalogService,
     *     cart: ShopCartService,
     *     account: ShopCustomerAccountService,
     *     sessionManager: ShopCustomerSessionManager,
     *     config: StorefrontConfigService
     * } $services
     * @param list<string> $allowedLocales
     * @return array{
     *     privacyService: ShopPrivacyStateService,
     *     guestController: ShopGuestPrivacyWebController,
     *     customerController: ShopCustomerPrivacyWebController,
     *     routeDispatcher: ShopPrivacyRouteDispatcher
     * }
     */
    public static function create(
        PDO $pdo,
        BootstrapRouteDispatcher $d,
        array $services,
        array $allowedLocales = ['pl', 'en'],
        ?ShopNewsletterCustomerPreferenceService $newsletterPrefService = null
    ): array {
        return self::createWithCore(
            $pdo,
            [
                'twig'            => $d->twig ?? new TwigEnvironment(new ArrayLoader([])),
                'responseFactory' => $d->psr17Factory,
                'session'         => $d->session,
                'csrfMiddleware'  => $d->csrfMiddleware,
            ],
            $services,
            $allowedLocales,
            $newsletterPrefService
        );
    }

    /**
     * @param array{
     *     twig: TwigEnvironment,
     *     responseFactory: ResponseFactoryInterface,
     *     session: SessionInterface,
     *     csrfMiddleware: ?MiddlewareInterface
     * } $core
     * @param array{
     *     catalog: ShopCatalogService,
     *     cart: ShopCartService,
     *     account: ShopCustomerAccountService,
     *     sessionManager: ShopCustomerSessionManager,
     *     config: StorefrontConfigService
     * } $services
     * @param list<string> $allowedLocales
     * @return array{
     *     privacyService: ShopPrivacyStateService,
     *     guestController: ShopGuestPrivacyWebController,
     *     customerController: ShopCustomerPrivacyWebController,
     *     routeDispatcher: ShopPrivacyRouteDispatcher
     * }
     */
    public static function createWithCore(
        PDO $pdo,
        array $core,
        array $services,
        array $allowedLocales = ['pl', 'en'],
        ?ShopNewsletterCustomerPreferenceService $newsletterPrefService = null
    ): array {
        $privacyRepo = new SqlShopPrivacyRepository($pdo);
        $privacyService = new ShopPrivacyStateService(
            $core['session'],
            $services['config'],
            $services['cart'],
            $privacyRepo,
            $allowedLocales,
            $newsletterPrefService
        );
        $responder = new ShopPrivacyHttpResponder(
            $core['twig'],
            $core['responseFactory'],
            new RequestValidationService(),
            $services['catalog'],
            $services['cart'],
            $services['sessionManager'],
            $core['session'],
            $services['config'],
            $services['account']
        );
        $guestController = new ShopGuestPrivacyWebController($privacyService, $responder);
        $customerController = new ShopCustomerPrivacyWebController(
            $privacyService,
            $responder,
            $services['account'],
            $newsletterPrefService
        );
        $routeDispatcher = new ShopPrivacyRouteDispatcher(
            $guestController,
            $core['responseFactory'],
            $core['csrfMiddleware']
        );

        return [
            'privacyService'     => $privacyService,
            'guestController'    => $guestController,
            'customerController' => $customerController,
            'routeDispatcher'    => $routeDispatcher,
        ];
    }
}
