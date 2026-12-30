<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Content\Forms\Application\Service\CmsNewsletterCustomerPreferenceService;
use App\Core\Content\Settings\Application\Service\CmsPrivacyStateService;
use App\Core\Content\Settings\Infrastructure\Repository\SqlTierPrivacyRepository;
use App\Core\Content\Settings\Presentation\Web\CmsCustomerPrivacyWebController;
use App\Core\Content\Settings\Presentation\Web\CmsGuestPrivacyWebController;
use App\Core\Content\Settings\Presentation\Web\CmsPrivacyHttpResponder;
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
 * @package App\Core\Content\Settings\Presentation\Dispatcher
 */
final class CmsPrivacyAssembler
{
    /**
     * @param array{
     *     catalog: CmsCatalogService,
     *     cart: CmsCartService,
     *     account: CmsCustomerAccountService,
     *     sessionManager: CmsCustomerSessionManager,
     *     config: CmsConfigService
     * } $services
     * @param list<string> $allowedLocales
     * @return array{
     *     privacyService: CmsPrivacyStateService,
     *     guestController: CmsGuestPrivacyWebController,
     *     customerController: CmsCustomerPrivacyWebController,
     *     routeDispatcher: CmsPrivacyRouteDispatcher
     * }
     */
    public static function create(
        PDO $pdo,
        BootstrapRouteDispatcher $d,
        array $services,
        array $allowedLocales = ['en', 'pl'],
        ?CmsNewsletterCustomerPreferenceService $newsletterPrefService = null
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
     *     catalog: CmsCatalogService,
     *     cart: CmsCartService,
     *     account: CmsCustomerAccountService,
     *     sessionManager: CmsCustomerSessionManager,
     *     config: CmsConfigService
     * } $services
     * @param list<string> $allowedLocales
     * @return array{
     *     privacyService: CmsPrivacyStateService,
     *     guestController: CmsGuestPrivacyWebController,
     *     customerController: CmsCustomerPrivacyWebController,
     *     routeDispatcher: CmsPrivacyRouteDispatcher
     * }
     */
    public static function createWithCore(
        PDO $pdo,
        array $core,
        array $services,
        array $allowedLocales = ['en', 'pl'],
        ?CmsNewsletterCustomerPreferenceService $newsletterPrefService = null
    ): array {
        $privacyRepo = new SqlTierPrivacyRepository($pdo);
        $privacyService = new CmsPrivacyStateService(
            $core['session'],
            $services['config'],
            $services['cart'],
            $privacyRepo,
            $allowedLocales,
            $newsletterPrefService
        );
        $responder = new CmsPrivacyHttpResponder(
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
        $guestController = new CmsGuestPrivacyWebController($privacyService, $responder);
        $customerController = new CmsCustomerPrivacyWebController(
            $privacyService,
            $responder,
            $services['account'],
            $newsletterPrefService
        );
        $routeDispatcher = new CmsPrivacyRouteDispatcher(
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
