<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogListingEnricher;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsOmnibusPriceService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Ecommerce\Wishlist\Application\Service\CmsWishlistService;
use App\Modules\Cms\Ecommerce\Wishlist\Infrastructure\Repository\SqlCmsWishlistRepository;
use App\Modules\Cms\Ecommerce\Wishlist\Presentation\Api\CmsWishlistApiController;
use App\Modules\Cms\Ecommerce\Wishlist\Presentation\Web\CmsWishlistWebController;
use LogicException;
use PDO;

/**
 * Presentation assembler wiring Tier 4 Storefront Wishlist services, REST API, and Web controllers.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class CmsWishlistAssembler
{
    /**
     * @param array{
     *     pdo: PDO,
     *     d: BootstrapRouteDispatcher,
     *     catalog: CmsCatalogService,
     *     cart: CmsCartService,
     *     sessionMgr: CmsCustomerSessionManager,
     *     account: CmsCustomerAccountService
     * } $shared
     * @return array{
     *     service: CmsWishlistService,
     *     api: CmsWishlistApiController,
     *     web: CmsWishlistWebController
     * }
     */
    public static function create(array $shared): array
    {
        $pdo = $shared['pdo'];
        $d = $shared['d'];
        if ($d->twig === null) {
            throw new LogicException('TwigEnvironment is required to instantiate CmsWishlistWebController.');
        }

        $policy = $shared['policy'] ?? new \App\Core\Security\Tier\Policy\CmsViewAccessPolicy();
        $service = new CmsWishlistService(new SqlCmsWishlistRepository($pdo), $shared['catalog'], $policy);
        $api = self::createApiController($pdo, $d->psr17Factory, $shared['sessionMgr'], $d->session, $service);
        $web = new CmsWishlistWebController(
            $service,
            $shared['account'],
            $shared['catalog'],
            $shared['cart'],
            $d->twig,
            $d->psr17Factory,
            $shared['sessionMgr'],
            $d->session,
            new CmsOmnibusPriceService($pdo),
            new CmsCatalogListingEnricher($pdo)
        );

        return [
            'service' => $service,
            'api'     => $api,
            'web'     => $web,
        ];
    }

    public static function createApiController(
        PDO $pdo,
        \Nyholm\Psr7\Factory\Psr17Factory $psr17,
        CmsCustomerSessionManager $sessionMgr,
        ?\Yiisoft\Session\SessionInterface $session = null,
        ?CmsWishlistService $service = null,
    ): CmsWishlistApiController {
        $resolved = $service ?? new CmsWishlistService(new SqlCmsWishlistRepository($pdo));

        return new CmsWishlistApiController($psr17, $resolved, $sessionMgr, $session);
    }
}
