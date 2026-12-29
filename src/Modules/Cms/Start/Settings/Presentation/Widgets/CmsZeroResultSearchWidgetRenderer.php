<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Widgets;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Grid\Widget\DeclarativeWidgetInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsDashboardAnalyticsService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Storefront Zero-Result Search Telemetry Gridstack Widget (`#29/#31/#35 Dashboard`):
 * Surfaces top customer search queries that returned `0` catalog results (`s_mod_search_zero_results_records`).
 */
final readonly class CmsZeroResultSearchWidgetRenderer implements DeclarativeWidgetInterface
{
    public const string WIDGET_NAME = 'shop_zero_result_searches';

    public function __construct(
        private CmsDashboardAnalyticsService $analyticsService,
        private PermissionGuard $guard
    ) {
    }

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'             => self::WIDGET_NAME,
            'label'            => 'Storefront Zero-Result Searches',
            'category'         => 'list',
            'target_tier'      => 'cms',
            'allowed_profiles' => ['cms'],
            'handler_class'    => self::class,
            'default_w'      => 6,
            'default_h'      => 4,
            'min_w'          => 4,
            'max_w'          => 12,
            'min_h'          => 3,
            'max_h'          => 8,
            'is_resizable'   => 1,
            'is_movable'     => 1,
            'is_active'      => 1,
            'is_system'      => 1,
            'source_module'  => 'products',
            'description'    => 'Top storefront search queries with zero matching catalog results.',
            'default_params' => ['limit' => 8],
        ];
    }

    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME || $widget->handlerClass === self::class;
    }

    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context
    ): string {
        if (!$this->guard->canView($context, 'products', 'products')) {
            throw new PermissionDeniedException('Access denied to module "products".');
        }

        $limit = max(1, min(20, (int) ($relation->widgetParams['limit'] ?? 8)));
        $rows = $this->analyticsService->getTopZeroResultQueries($limit);
        if ($rows === null) {
            return '<div class="p-3 text-secondary small">No zero-result search telemetry recorded yet.</div>';
        }
        if ($rows === []) {
            return '<div class="p-3 text-secondary small">All recent customer searches matched products.</div>';
        }

        $html = '<div class="table-responsive p-2"><table class="table table-sm align-middle mb-0 small">'
            . '<thead><tr><th>Query</th><th class="text-end">Searches</th><th class="text-end">Action</th></tr></thead>'
            . '<tbody>';
        foreach ($rows as $row) {
            $rawTerm = (string) $row['raw_query'];
            $q = htmlspecialchars($rawTerm, ENT_QUOTES, 'UTF-8');
            $hits = (int) $row['hits_count'];
            $href = '/module/search_synonyms/create?source_term=' . rawurlencode($rawTerm);
            $html .= '<tr><td><code>' . $q . '</code></td>'
                . '<td class="text-end fw-bold tabular-nums">' . $hits . '</td>'
                . '<td class="text-end"><a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8')
                . '" class="btn btn-sm btn-outline-primary py-0 px-2">+ Add Synonym</a></td></tr>';
        }

        return $html . '</tbody></table></div>';
    }
}
