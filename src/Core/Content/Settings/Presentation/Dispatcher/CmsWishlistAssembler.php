<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Commerce\Cart\Application\Service\CmsCartService;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogListingEnricher;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Application\Service\CmsOmnibusPriceService;
use App\Core\Portal\Account\Application\Service\CmsCustomerAccountService;
use App\Core\Portal\Account\Application\Service\CmsCustomerSessionManager;
use App\Core\Commerce\Wishlist\Application\Service\CmsWishlistService;
use App\Core\Commerce\Wishlist\Infrastructure\Repository\SqlTierWishlistRepository;
use App\Core\Commerce\Wishlist\Presentation\Api\CmsWishlistApiController;
use App\Core\Commerce\Wishlist\Presentation\Web\CmsWishlistWebController;
use LogicException;
use PDO;

/**
 * Presentation assembler wiring Tier 4 Storefront Wishlist services, REST API, and Web controllers.
 *
 * @package App\Core\Content\Settings\Presentation\Dispatcher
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

        $policy = $shared['policy'] ?? new \App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy();
        $service = new CmsWishlistService(new SqlTierWishlistRepository($pdo), $shared['catalog'], $policy);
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
        $resolved = $service ?? new CmsWishlistService(new SqlTierWishlistRepository($pdo));

        return new CmsWishlistApiController($psr17, $resolved, $sessionMgr, $session);
    }
}
