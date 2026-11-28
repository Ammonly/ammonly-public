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
 * Widget Registry.
 *
 * Central registry holding all registered WidgetRendererInterface implementations
 * and dispatching render calls for Gridstack tiles.
 *
 * @package App\Core\Grid\Widget
 */
final class WidgetRegistry implements WidgetRegistryInterface
{
    /**
     * @var array<int, WidgetRendererInterface>
     */
    private array $renderers = [];

    /**
     * WidgetRegistry constructor.
     *
     * @param array<int, WidgetRendererInterface> $renderers Initial renderers.
     */
    public function __construct(array $renderers = [])
    {
        foreach ($renderers as $renderer) {
            $this->addRenderer($renderer);
        }
    }

    /**
     * Registers a widget renderer.
     *
     * @param WidgetRendererInterface $renderer Renderer instance.
     */
    public function addRenderer(WidgetRendererInterface $renderer): void
    {
        $this->renderers[] = $renderer;
    }

    /**
     * Finds a supporting renderer for the given widget metadata.
     *
     * @param WidgetMetadata $widget Widget metadata.
     * @return WidgetRendererInterface|null Supporting renderer or null.
     */
    public function getRenderer(WidgetMetadata $widget): ?WidgetRendererInterface
    {
        return array_find(
            $this->renderers,
            static fn(WidgetRendererInterface $renderer): bool => $renderer->supports($widget)
        );
    }

    /**
     * Renders a widget tile HTML.
     *
     * @param RelationGridMetadata   $relation Relation placement configuration.
     * @param ServerRequestInterface $request  Server request.
     * @param PermissionContext      $context  Security context.
     * @return string Rendered HTML.
     */
    public function renderWidget(
        RelationGridMetadata   $relation,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string {
        $widget = $relation->widget;
        if ($widget === null) {
            return '<div class="alert alert-warning m-3">Widget definition not found.</div>';
        }

        $renderer = $this->getRenderer($widget);
        if ($renderer === null) {
            return '<div class="alert alert-info m-3">No renderer registered for widget: '
                . htmlspecialchars($widget->label, ENT_QUOTES, 'UTF-8') . '</div>';
        }

        return $renderer->render($relation, $request, $context);
    }
}
