<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Navigation\SidebarMenu\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Panel\System\Menu\Application\Service\MenuTreeApplicationService;
use App\Modules\Panel\System\Menu\Presentation\Api\MenuApiController;
use App\Plugins\Navigation\NavigationMenu\Presentation\Block\NavigationMenuBlock;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Sidebar Dynamic Menu Page Plugin (delegates vertical rendering to `NavigationMenuBlock`).
 */
final readonly class SidebarMenuBlock implements BlockInterface
{
    private NavigationMenuBlock $navigationBlock;

    public function __construct(
        MenuApiController|TierApiClientInterface|ApiClientInterface|MenuTreeApplicationService $menuSource,
        TwigEnvironment $twig,
        ?ServerRequestInterface $request = null,
    ) {
        $this->navigationBlock = new NavigationMenuBlock($menuSource, $twig, $request);
    }

    /** {@inheritdoc} */
    public function render(array $context = []): string
    {
        return $this->navigationBlock->render(
            array_merge($context, ['display_variant' => NavigationMenuBlock::VARIANT_VERTICAL])
        );
    }
}
