<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Grid\Widget\Application\WidgetMapDataServiceInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Map Widget Renderer.
 *
 * Renders interactive Leaflet GIS map tiles inside Gridstack layouts.
 * Supports direct and relational geographic address representations.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class MapWidgetRenderer implements WidgetRendererInterface
{
    /**
     * MapWidgetRenderer constructor.
     *
     * @param WidgetMapDataServiceInterface $mapDataService Map data aggregation engine.
     * @param TwigEnvironment               $twig           Twig template environment.
     */
    public function __construct(
        private WidgetMapDataServiceInterface $mapDataService,
        private TwigEnvironment               $twig
    ) {
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === 'custom_map'
            || $widget->category === 'map'
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Core\\Grid\\Widget\\MapWidgetRenderer';
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata   $relation,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string {
        $params = $relation->widgetParams;
        $mapData = $this->mapDataService->computeMapData($params, $context);

        return $this->twig->render('engine/partials/widget_map_tile.twig', [
            'relation'   => $relation,
            'map_data'   => $mapData,
            'icon_class' => 'bi bi-geo-alt-fill',
        ]);
    }
}
