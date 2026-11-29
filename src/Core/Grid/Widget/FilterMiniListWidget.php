<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Grid\Widget\Application\FilterMiniListQueryService;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Filter Mini-List Dashboard Widget (`FilterMiniListWidget`).
 *
 * Displays a live table of records on the Gridstack dashboard sourced from any saved filter
 * (`<prefix>core_filter_records`) in the active tier, with configurable columns, row limit,
 * ACL/owner enforcement, and quick links to open each record.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class FilterMiniListWidget implements DeclarativeWidgetInterface
{
    public const string WIDGET_NAME = 'filter_mini_list';
    private const string TEMPLATE_PATH = 'engine/partials/widget_list_tile.twig';

    public function __construct(
        private FilterMiniListQueryService $queryService,
        private TwigEnvironment $twig,
    ) {
    }

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'             => self::WIDGET_NAME,
            'label'            => 'Saved Filter Mini List',
            'category'         => 'list',
            'handler_class'    => self::class,
            'default_w'        => 6,
            'default_h'        => 5,
            'min_w'            => 3,
            'max_w'            => 12,
            'min_h'            => 3,
            'max_h'            => 12,
            'is_resizable'     => 1,
            'is_movable'       => 1,
            'is_active'        => 1,
            'is_system'        => 1,
            'description'      => 'Live mini-list of records sourced from any saved filter with record quick links',
            'target_placement' => 'dashboard',
            'default_params'   => [
                'type'  => 'list',
                'limit' => FilterMiniListQueryService::DEFAULT_LIMIT,
            ],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME
            || $widget->handlerClass === self::class
            || $widget->handlerClass === 'App\\Core\\Grid\\Widget\\FilterMiniListWidget';
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $queryParams = $request->getQueryParams();
        $effectiveParams = $relation->widgetParams;
        if (isset($queryParams['limit']) && is_numeric($queryParams['limit'])) {
            $effectiveParams['limit'] = (int) $queryParams['limit'];
        }
        if (isset($queryParams['page']) && is_numeric($queryParams['page'])) {
            $effectiveParams['page'] = (int) $queryParams['page'];
        }
        if (empty($effectiveParams['route_prefix'])) {
            $basePath = $request->getAttribute('base_path');
            if (!is_string($basePath) || $basePath === '') {
                $globalBase = $this->twig->getGlobals()['base_path'] ?? '';
                $basePath = is_string($globalBase) ? $globalBase : '';
            }
            if (trim($basePath, '/') !== '') {
                $effectiveParams['route_prefix'] = trim($basePath, '/');
            }
        }

        $listData = $this->queryService->fetchMiniListData($effectiveParams, $context);
        if ($this->twig->getLoader()->exists(self::TEMPLATE_PATH)) {
            return $this->twig->render(self::TEMPLATE_PATH, [
                'relation'   => $relation,
                'list_data'  => $listData,
                'icon_class' => 'bi bi-funnel',
            ]);
        }

        return $this->renderFallbackHtml($relation, $listData);
    }

    /**
     * Renders semantic HTML fallback when Twig filesystem templates are not mounted (e.g. unit tests).
     *
     * @param array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     record_base_url: string,
     *     route_url: string
     * } $listData
     */
    private function renderFallbackHtml(RelationGridMetadata $relation, array $listData): string
    {
        $title = htmlspecialchars($relation->label, ENT_QUOTES, 'UTF-8');
        $total = (int) $listData['total'];
        if ($listData['records'] === []) {
            return sprintf(
                '<div class="card widget-list-card" id="widget-tile-%d" data-widget-type="list">'
                . '<header class="card-header"><h4>%s</h4><span class="badge">%d</span></header>'
                . '<div class="card-body">No records found.</div></div>',
                $relation->id,
                $title,
                $total,
            );
        }

        $headers = '';
        foreach ($listData['columns'] as $col) {
            $headers .= '<th>' . htmlspecialchars($col->label, ENT_QUOTES, 'UTF-8') . '</th>';
        }
        $headers .= '<th></th>';

        $rowsHtml = '';
        $baseUrl = $listData['record_base_url'];
        foreach ($listData['records'] as $row) {
            $rowsHtml .= '<tr>';
            foreach ($listData['columns'] as $col) {
                $val = (string) ($row[$col->fieldKey] ?? $row[$col->columnExpression] ?? '-');
                $rowsHtml .= '<td>' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '</td>';
            }
            $linkHtml = '';
            if ($baseUrl !== '' && isset($row['id'])) {
                $href = htmlspecialchars($baseUrl . '/' . (int) $row['id'], ENT_QUOTES, 'UTF-8');
                $linkHtml = '<a href="' . $href . '" class="btn-open-record">Open</a>';
            }
            $rowsHtml .= '<td>' . $linkHtml . '</td></tr>';
        }

        return sprintf(
            '<div class="card widget-list-card" id="widget-tile-%d" data-widget-type="list">'
            . '<header class="card-header"><h4>%s</h4><span class="badge">%d</span></header>'
            . '<div class="card-body"><table class="table"><thead><tr>%s</tr></thead>'
            . '<tbody>%s</tbody></table></div></div>',
            $relation->id,
            $title,
            $total,
            $headers,
            $rowsHtml,
        );
    }
}
