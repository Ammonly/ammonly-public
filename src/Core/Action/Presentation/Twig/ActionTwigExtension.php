<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Action\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Action\Application\Service\ActionRegistryService;
use App\Core\Action\Domain\Model\ActionMetadata;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig Extension for accessing metadata-driven actions in views.
 *
 * @package App\Core\Action\Presentation\Twig
 */
final class ActionTwigExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly ActionRegistryService $actionRegistry,
    ) {
    }

    /**
     * @return array<int, ActionMetadata>
     */
    #[AsTwigFunction('get_record_detail_actions')]
    public function getRecordDetailActions(string $moduleName): array
    {
        return $this->actionRegistry->getRecordDetailActions($moduleName);
    }

    /**
     * @return array<int, ActionMetadata>
     */
    #[AsTwigFunction('get_grid_bulk_actions')]
    public function getGridBulkActions(string $moduleName): array
    {
        return $this->actionRegistry->getBulkActions($moduleName);
    }

    /**
     * @return array<int, ActionMetadata>
     */
    #[AsTwigFunction('get_grid_toolbar_actions')]
    public function getGridToolbarActions(string $moduleName): array
    {
        return $this->actionRegistry->getToolbarActions($moduleName);
    }
}
