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
 * First-Party Storefront Conversion Funnel Gridstack Widget (`#29/#31/#35 Dashboard`):
 * Displays Active Products -> Active Carts -> Placed Orders -> Paid Orders without third-party trackers.
 */
final readonly class CmsConversionFunnelWidgetRenderer implements DeclarativeWidgetInterface
{
    public const string WIDGET_NAME = 'shop_conversion_funnel';
    private const string DIV_CLOSE = '</div>';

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
            'label'            => 'Storefront Conversion Funnel',
            'category'         => 'kpi',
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
            'source_module'  => 'orders',
            'description'    => 'First-party storefront conversion funnel (Catalog -> Carts -> Orders -> Paid).',
            'default_params' => ['date_range' => '30d'],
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
        if (!$this->guard->canView($context, 'orders', 'orders')) {
            throw new PermissionDeniedException('Access denied to module "orders".');
        }

        $counts = $this->analyticsService->getConversionFunnelCounts();
        $carts = $counts['carts'];
        $orders = $counts['orders'];
        $convPct = $carts > 0 ? number_format(min(100.0, ($orders / $carts) * 100.0), 1, '.', '') : '0.0';
        $pdpViews = (int) ($counts['pdp_views'] ?? 0);
        $chkEntries = (int) ($counts['checkout_entries'] ?? 0);
        $recovered = (int) ($counts['recovered_carts'] ?? 0);
        $coupons = (int) ($counts['coupon_orders'] ?? 0);

        return '<div class="p-3">'
            . '<div class="row g-2 text-center mb-2">'
            . $this->renderTile('Catalog', (string) $counts['products'])
            . $this->renderTile('PDP Views (30d)', (string) $pdpViews)
            . $this->renderTile('Active Carts', (string) $carts)
            . $this->renderTile('Checkouts (30d)', (string) $chkEntries)
            . self::DIV_CLOSE
            . '<div class="row g-2 text-center">'
            . $this->renderTile('Orders', (string) $orders)
            . $this->renderTile('Paid (' . $convPct . '%)', (string) $counts['paid'])
            . $this->renderTile('Coupon Orders', (string) $coupons)
            . $this->renderTile('Recovered Carts', (string) $recovered)
            . self::DIV_CLOSE . self::DIV_CLOSE;
    }

    private function renderTile(string $label, string $val): string
    {
        $safeLbl = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
        $safeVal = htmlspecialchars($val, ENT_QUOTES, 'UTF-8');

        return '<div class="col-6 col-md-3"><div class="border rounded-3 p-2">'
            . '<div class="text-secondary small">' . $safeLbl . self::DIV_CLOSE
            . '<div class="h3 fw-bold mb-0 tabular-nums">' . $safeVal . self::DIV_CLOSE
            . self::DIV_CLOSE . self::DIV_CLOSE;
    }
}
