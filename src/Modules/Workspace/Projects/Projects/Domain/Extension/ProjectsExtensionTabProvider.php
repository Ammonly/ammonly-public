<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Extension Tab Provider for Projects module (Gantt charts).
 *
 * @package App\Modules\Workspace\Start\Users\Projects\Domain\Extension
 */
final readonly class ProjectsExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    private const string GANTT_LABEL = 'Gantt Chart';
    private const string GANTT_ICON = 'bi bi-bar-chart-steps';

    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return in_array(strtolower($moduleName), ['projects', 'project_stages'], true);
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        return match (strtolower($moduleName)) {
            'projects' => [
                [
                    'id'        => 'project_gantt',
                    'label'     => self::GANTT_LABEL,
                    'category'  => 'app',
                    'icon'      => self::GANTT_ICON,
                    'partial'   => '@Projects/partials/gantt_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail'],
                ],
            ],
            'project_stages' => [
                [
                    'id'        => 'stage_gantt',
                    'label'     => self::GANTT_LABEL,
                    'category'  => 'app',
                    'icon'      => self::GANTT_ICON,
                    'partial'   => '@Projects/partials/stage_gantt_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail'],
                ],
            ],
            default => [],
        };
    }
}
