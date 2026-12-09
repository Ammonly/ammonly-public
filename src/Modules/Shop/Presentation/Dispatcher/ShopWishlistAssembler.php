<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogListingEnricher;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Wishlist\Application\Service\ShopWishlistService;
use App\Modules\Shop\Wishlist\Infrastructure\Repository\SqlShopWishlistRepository;
use App\Modules\Shop\Wishlist\Presentation\Api\ShopWishlistApiController;
use App\Modules\Shop\Wishlist\Presentation\Web\ShopWishlistWebController;
use LogicException;
use PDO;

/**
 * Presentation assembler wiring Tier 4 Storefront Wishlist services, REST API, and Web controllers.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopWishlistAssembler
{
    /**
     * @param array{
     *     pdo: PDO,
     *     d: BootstrapRouteDispatcher,
     *     catalog: ShopCatalogService,
     *     cart: ShopCartService,
     *     sessionMgr: ShopCustomerSessionManager,
     *     account: ShopCustomerAccountService
     * } $shared
     * @return array{
     *     service: ShopWishlistService,
     *     api: ShopWishlistApiController,
     *     web: ShopWishlistWebController
     * }
     */
    public static function create(array $shared): array
    {
        $pdo = $shared['pdo'];
        $d = $shared['d'];
        if ($d->twig === null) {
            throw new LogicException('TwigEnvironment is required to instantiate ShopWishlistWebController.');
        }

        $policy = $shared['policy'] ?? new \App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy();
        $service = new ShopWishlistService(new SqlShopWishlistRepository($pdo), $shared['catalog'], $policy);
        $api = self::createApiController($pdo, $d->psr17Factory, $shared['sessionMgr'], $d->session, $service);
        $web = new ShopWishlistWebController(
            $service,
            $shared['account'],
            $shared['catalog'],
            $shared['cart'],
            $d->twig,
            $d->psr17Factory,
            $shared['sessionMgr'],
            $d->session,
            new ShopOmnibusPriceService($pdo),
            new ShopCatalogListingEnricher($pdo)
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
        ShopCustomerSessionManager $sessionMgr,
        ?\Yiisoft\Session\SessionInterface $session = null,
        ?ShopWishlistService $service = null,
    ): ShopWishlistApiController {
        $resolved = $service ?? new ShopWishlistService(new SqlShopWishlistRepository($pdo));

        return new ShopWishlistApiController($psr17, $resolved, $sessionMgr, $session);
    }
}
