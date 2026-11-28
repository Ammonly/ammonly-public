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
 * Widget Renderer Interface.
 *
 * Contract for rendering a widget tile's inner HTML/Twig partial
 * based on relation parameters, request query and permission context.
 *
 * @package App\Core\Grid\Widget
 */
interface WidgetRendererInterface
{
    /**
     * Determines if this renderer handles the given widget metadata or relation.
     *
     * @param WidgetMetadata $widget Widget catalog metadata.
     * @return bool True if supported.
     */
    public function supports(WidgetMetadata $widget): bool;

    /**
     * Renders the widget content into an HTML string.
     *
     * @param RelationGridMetadata   $relation Relation placement configuration with runtime params.
     * @param ServerRequestInterface $request  Active PSR-7 HTTP request.
     * @param PermissionContext      $context  Active user security context.
     * @return string Rendered HTML content.
     */
    public function render(
        RelationGridMetadata   $relation,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string;
}
