<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Interface for central widget registry.
 *
 * @package App\Core\Grid\Widget
 */
interface WidgetRegistryInterface
{
    /**
     * Registers a widget renderer.
     */
    public function addRenderer(WidgetRendererInterface $renderer): void;

    /**
     * Finds a supporting renderer for the given widget metadata.
     */
    public function getRenderer(WidgetMetadata $widget): ?WidgetRendererInterface;

    /**
     * Renders a widget tile HTML.
     */
    public function renderWidget(
        RelationGridMetadata   $relation,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string;
}
