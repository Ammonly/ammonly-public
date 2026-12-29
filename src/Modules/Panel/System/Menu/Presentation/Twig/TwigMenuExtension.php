<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use App\Modules\Panel\System\Menu\Presentation\Api\MenuApiController;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use Twig\Attribute\AsTwigFunction;

/**
 * Exposes the CBAC-authorized database menu tree (`authorized_menu_tree()`) to Twig templates
 * such as mobile launchers without static hardcoded navigation arrays.
 */
final class TwigMenuExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly MenuApiController $menuApiController
    ) {
    }

    /** @return list<array<string, mixed>> */
    #[AsTwigFunction('authorized_menu_tree')]
    public function getAuthorizedMenuTree(): array
    {
        try {
            $response = $this->menuApiController->tree(null);
            $payload = JsonArrayHelper::decode((string) $response->getBody());
            $raw = $payload['tree'] ?? ($payload['data'] ?? []);
            if (!is_array($raw)) {
                return [];
            }

            $list = [];
            foreach ($raw as $item) {
                if (is_array($item)) {
                    $list[] = $item;
                }
            }

            return $list;
        } catch (Exception $e) {
            error_log('[TwigMenuExtension] authorized_menu_tree failed: ' . $e->getMessage());

            return [];
        }
    }
}
