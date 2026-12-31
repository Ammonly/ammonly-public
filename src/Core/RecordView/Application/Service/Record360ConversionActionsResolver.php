<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Resolves CBAC-gated document conversion buttons ("Create B from A") for Record 360°
 * and LineItems editor footers across sales, accounting, and logistics documents.
 */
final readonly class Record360ConversionActionsResolver
{
    private const string LBL_CREATE_VAT = 'Create VAT Invoice';
    private const string LBL_CREATE_PROFORMA = 'Create Proforma';
    private const string LBL_CREATE_WZ = 'Create WZ';
    private const string LBL_CREATE_PZ = 'Create PZ';
    private const string ICON_INVOICE = 'bi bi-receipt-cutoff';
    private const string ICON_PROFORMA = 'bi bi-file-earmark-ruled';
    private const string ICON_WZ = 'bi bi-box-arrow-up';
    private const string ICON_PZ = 'bi bi-box-arrow-in-down';

    /**
     * @return list<array{url: string, label: string, domain: string, icon: string, btn_class: string, confirm: string}>
     */
    public static function resolve(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        $mod = strtolower(trim($moduleName));
        if ($recordId <= 0 || $mod === '') {
            return [];
        }
        $actions = [];
        foreach (self::buildModuleSpecs($mod, $recordId) as $spec) {
            $canCreate = ($context === null || $guard === null)
                ? true
                : $guard->canAction($context, 'create', $spec['target']);
            if ($canCreate) {
                unset($spec['target']);
                $actions[] = $spec;
            }
        }

        return $actions;
    }

    /**
     * @return list<array{
     *     target: string,
     *     url: string,
     *     label: string,
     *     domain: string,
     *     icon: string,
     *     btn_class: string,
     *     confirm: string
     * }>
     */
    private static function buildModuleSpecs(string $mod, int $id): array
    {
        $hx = "/htmx/logistics/conversions/{$mod}/{$id}";

        return match ($mod) {
            'quotes' => [
                ['target' => 'orders', 'url' => "/quotes/{$id}/convert-to-order", 'label' => 'Convert to Order',
                    'domain' => 'quotes', 'icon' => 'bi bi-cart-check', 'btn_class' => 'btn-success', 'confirm' => ''],
                ['target' => 'proforma_invoices', 'url' => "{$hx}/proforma_invoices",
                    'label' => self::LBL_CREATE_PROFORMA, 'domain' => 'action', 'icon' => self::ICON_PROFORMA,
                    'btn_class' => 'btn-outline-info',
                    'confirm' => 'Create a draft Proforma Invoice with items copied from this Quote?'],
                ['target' => 'invoices', 'url' => "{$hx}/invoices", 'label' => self::LBL_CREATE_VAT,
                    'domain' => 'action', 'icon' => self::ICON_INVOICE, 'btn_class' => 'btn-outline-primary',
                    'confirm' => 'Create a draft VAT Invoice with items copied from this Quote?'],
            ],
            'orders' => [
                ['target' => 'proforma_invoices', 'url' => "{$hx}/proforma_invoices",
                    'label' => self::LBL_CREATE_PROFORMA, 'domain' => 'action', 'icon' => self::ICON_PROFORMA,
                    'btn_class' => 'btn-outline-info',
                    'confirm' => 'Create a draft Proforma Invoice with items copied from this Order?'],
                ['target' => 'invoices', 'url' => "{$hx}/invoices", 'label' => self::LBL_CREATE_VAT,
                    'domain' => 'action', 'icon' => self::ICON_INVOICE, 'btn_class' => 'btn-outline-success',
                    'confirm' => 'Create a draft VAT Invoice with items copied from this Order?'],
                ['target' => 'goods_issues', 'url' => "{$hx}/goods_issues", 'label' => self::LBL_CREATE_WZ,
                    'domain' => 'logistics', 'icon' => self::ICON_WZ, 'btn_class' => 'btn-outline-primary',
                    'confirm' => 'Create a draft Goods Issue (WZ) document with items copied from this Order?'],
                ['target' => 'goods_receipts', 'url' => "{$hx}/goods_receipts", 'label' => self::LBL_CREATE_PZ,
                    'domain' => 'logistics', 'icon' => self::ICON_PZ, 'btn_class' => 'btn-outline-secondary',
                    'confirm' => 'Create a draft Goods Receipt (PZ) document with items copied from this Order?'],
                ['target' => 'purchase_orders', 'url' => "{$hx}/purchase_orders", 'label' => 'Create Purchase Order',
                    'domain' => 'action', 'icon' => 'bi bi-bag-plus', 'btn_class' => 'btn-outline-secondary',
                    'confirm' => 'Create a draft Purchase Order with items copied from this Order?'],
            ],
            'purchase_orders' => [
                ['target' => 'goods_receipts', 'url' => "{$hx}/goods_receipts", 'label' => self::LBL_CREATE_PZ,
                    'domain' => 'logistics', 'icon' => self::ICON_PZ, 'btn_class' => 'btn-success',
                    'confirm' => 'Create a draft Goods Receipt (PZ) on the target warehouse from this Purchase Order?'],
                ['target' => 'cost_invoices', 'url' => "{$hx}/cost_invoices", 'label' => 'Create Cost Invoice',
                    'domain' => 'action', 'icon' => 'bi bi-receipt', 'btn_class' => 'btn-outline-primary',
                    'confirm' => 'Create a draft Cost Invoice with items copied from this Purchase Order?'],
            ],
            'warehouse_transfers_out' => [
                ['target' => 'warehouse_transfers_in', 'url' => "{$hx}/warehouse_transfers_in", 'label' => 'Create MP',
                    'domain' => 'action', 'icon' => 'bi bi-arrow-left-right', 'btn_class' => 'btn-success',
                    'confirm' => 'Create a paired draft Transfer Receipt (MP) on the destination warehouse?'],
            ],
            'proforma_invoices' => [
                ['target' => 'invoices', 'url' => "{$hx}/invoices", 'label' => self::LBL_CREATE_VAT,
                    'domain' => 'action', 'icon' => self::ICON_INVOICE, 'btn_class' => 'btn-outline-success',
                    'confirm' => 'Create a draft VAT Invoice with items copied from this Proforma?'],
            ],
            'invoices' => [
                ['target' => 'goods_issues', 'url' => "{$hx}/goods_issues", 'label' => self::LBL_CREATE_WZ,
                    'domain' => 'logistics', 'icon' => self::ICON_WZ, 'btn_class' => 'btn-outline-primary',
                    'confirm' => 'Create a draft Goods Issue (WZ) document with items copied from this Invoice?'],
            ],
            'cost_invoices' => [
                ['target' => 'goods_receipts', 'url' => "{$hx}/goods_receipts", 'label' => self::LBL_CREATE_PZ,
                    'domain' => 'logistics', 'icon' => self::ICON_PZ, 'btn_class' => 'btn-outline-primary',
                    'confirm' => 'Create a draft Goods Receipt (PZ) with items copied from this Purchase Invoice?'],
            ],
            'carts' => [
                ['target' => 'orders', 'url' => "/carts/{$id}/convert/order", 'label' => 'Convert to Order',
                    'domain' => 'carts', 'icon' => 'bi bi-bag-check', 'btn_class' => 'btn-success',
                    'confirm' => 'Convert this cart into an Order with current prices?'],
                ['target' => 'quotes', 'url' => "/carts/{$id}/convert/quote", 'label' => 'Convert to Quote',
                    'domain' => 'carts', 'icon' => 'bi bi-file-earmark-richtext', 'btn_class' => 'btn-outline-primary',
                    'confirm' => 'Convert this cart into a Quote with current prices?'],
                ['target' => 'opportunities', 'url' => "/carts/{$id}/convert/opportunity",
                    'label' => 'Convert to Opportunity', 'domain' => 'carts', 'icon' => 'bi bi-bullseye',
                    'btn_class' => 'btn-outline-info', 'confirm' => 'Create a new Sales Opportunity from this cart?'],
            ],
            default => [],
        };
    }
}
