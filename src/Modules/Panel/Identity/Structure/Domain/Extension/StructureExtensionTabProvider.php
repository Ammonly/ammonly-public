<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Extension Tab Provider for Structure module (Structure Map Tab).
 *
 * @package App\Modules\Workspace\Start\Users\Structure\Domain\Extension
 */
final readonly class StructureExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return in_array(strtolower($moduleName), ['structure', 'system_structure'], true);
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        return [
            [
                'id'        => 'structure_map',
                'label'     => 'Locations Map',
                'category'  => 'app',
                'icon'      => 'bi bi-geo-alt',
                'partial'   => '@Structure/partials/structure_map_tab.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail'],
            ],
        ];
    }
}
