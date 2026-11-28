<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Grid\Widget\Application\WidgetListQueryServiceInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * List Widget Renderer.
 *
 * Renders mini data tables of filtered module records inside Gridstack tiles.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class ListWidgetRenderer implements WidgetRendererInterface
{
    /**
     * ListWidgetRenderer constructor.
     *
     * @param WidgetListQueryServiceInterface $listQueryService List query service.
     * @param TwigEnvironment                 $twig             Twig template environment.
     */
    public function __construct(
        private WidgetListQueryServiceInterface $listQueryService,
        private TwigEnvironment                 $twig
    ) {
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === 'custom_list'
            || $widget->category === 'list'
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Core\\Grid\\Widget\\ListWidgetRenderer';
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata   $relation,
        ServerRequestInterface $request,
        PermissionContext      $context
    ): string {
        $listData = $this->listQueryService->fetchListWidgetData($relation->widgetParams, $context);

        return $this->twig->render('engine/partials/widget_list_tile.twig', [
            'relation'   => $relation,
            'list_data'  => $listData,
            'icon_class' => 'bi bi-table',
        ]);
    }
}
