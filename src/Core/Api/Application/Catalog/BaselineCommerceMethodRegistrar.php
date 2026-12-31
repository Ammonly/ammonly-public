<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Baseline Commerce API Method Registrar.
 *
 * Registers tax, discount, currency, pricing calculation, and quote conversion endpoints.
 *
 * @package App\Core\Api\Application\Catalog
 */
final class BaselineCommerceMethodRegistrar
{
    private const string PATH_TAX_RATES_ID = '/api/v1/tax/rates/{id}';
    private const string PATH_TAX_GROUPS_ID = '/api/v1/tax/groups/{id}';
    private const string PATH_TAX_RULES_ID = '/api/v1/tax/rules/{id}';
    private const string PATH_DISCOUNTS_ID = '/api/v1/discounts/{id}';

    public static function register(ApiMethodCatalog $catalog): void
    {
        $all = AppTier::cases();
        $commerceTiers = array_values(array_filter(
            $all,
            static fn(AppTier $t): bool => \App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability(
                $t,
                'commerce_catalog'
            )
        ));
        $conversionTiers = array_values(array_filter(
            $all,
            static fn(AppTier $t): bool => \App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability(
                $t,
                'sales_conversions'
            )
        ));
        $controlPlaneTiers = array_values(array_filter(
            $all,
            static fn(AppTier $t): bool => \App\Core\Tier\Application\Policy\TierAccessPolicy::canManageSystemMetadata(
                $t
            )
        ));
        $panelAndCommerce = array_values(array_unique([...$controlPlaneTiers, ...$commerceTiers], SORT_REGULAR));

        self::registerTaxMethods($catalog, $panelAndCommerce);
        self::registerDiscountMethods($catalog, $panelAndCommerce);
        self::registerCurrencyMethods($catalog, $panelAndCommerce);
        self::registerPricingAndQuoteMethods($catalog, $panelAndCommerce, $conversionTiers);
        self::registerInvoiceMethods($catalog, $commerceTiers);
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerTaxMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rates.list', 'GET', '/api/v1/tax/rates', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rates.create', 'POST', '/api/v1/tax/rates', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rates.read', 'GET', self::PATH_TAX_RATES_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rates.update', 'PUT', self::PATH_TAX_RATES_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rates.delete', 'DELETE', self::PATH_TAX_RATES_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.groups.list', 'GET', '/api/v1/tax/groups', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.groups.create', 'POST', '/api/v1/tax/groups', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.groups.read', 'GET', self::PATH_TAX_GROUPS_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.groups.update', 'PUT', self::PATH_TAX_GROUPS_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.groups.delete', 'DELETE', self::PATH_TAX_GROUPS_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rules.list', 'GET', '/api/v1/tax/rules', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rules.create', 'POST', '/api/v1/tax/rules', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rules.read', 'GET', self::PATH_TAX_RULES_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rules.update', 'PUT', self::PATH_TAX_RULES_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.rules.delete', 'DELETE', self::PATH_TAX_RULES_ID, 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.calculate', 'POST', '/api/v1/tax/calculate', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.tax.simulate', 'POST', '/api/v1/tax/simulate', 'Tax',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerDiscountMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'commerce.discounts.list', 'GET', '/api/v1/discounts', 'Discount',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.discounts.create', 'POST', '/api/v1/discounts', 'Discount',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.discounts.read', 'GET', self::PATH_DISCOUNTS_ID, 'Discount',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.discounts.update', 'PUT', self::PATH_DISCOUNTS_ID, 'Discount',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.discounts.patch', 'PATCH', self::PATH_DISCOUNTS_ID, 'Discount',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.discounts.delete', 'DELETE', self::PATH_DISCOUNTS_ID, 'Discount',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerCurrencyMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.list', 'GET', '/api/v1/currencies', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.create', 'POST', '/api/v1/currencies', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.sync', 'POST', '/api/v1/currencies/sync', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.history', 'GET', '/api/v1/currencies/history', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.rate', 'POST', '/api/v1/currencies/{code}/rate', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.base', 'POST', '/api/v1/currencies/{code}/base', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.status', 'PATCH', '/api/v1/currencies/{code}/status', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.history', 'GET', '/api/v1/currencies/{code}/history', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $currencyCodePath = '/api/v1/currencies/{code}';
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.detail', 'GET', $currencyCodePath, 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.update', 'PUT', $currencyCodePath, 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.delete', 'DELETE', $currencyCodePath, 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $panelAndWorkspace
     * @param list<AppTier> $workspaceOnly
     */
    private static function registerPricingAndQuoteMethods(
        ApiMethodCatalog $catalog,
        array $panelAndWorkspace,
        array $workspaceOnly
    ): void {
        $catalog->register(new ApiMethodDefinition(
            'commerce.user_pricing.taxes', 'GET', '/api/v1/user/pricing/taxes', 'Pricing',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $panelAndWorkspace
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.user_pricing.discounts', 'GET', '/api/v1/user/pricing/discounts', 'Pricing',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $panelAndWorkspace
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.line_items.calculate', 'POST', '/api/v1/line-items/calculate', 'LineItems',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.quotes.convert', 'POST', '/api/v1/quotes/convert-to-order', 'Quotes',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.inquiries.convert', 'POST', '/api/v1/inquiries/{id}/convert-to-opportunity', 'Inquiries',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.carts.convert', 'POST', '/api/v1/carts/{id}/convert/{target}', 'Carts',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
    }

    /**
     * @param list<AppTier> $workspaceOnly
     */
    private static function registerInvoiceMethods(ApiMethodCatalog $catalog, array $workspaceOnly): void
    {
        $visualizationTiers = AppTier::cases();
        $catalog->register(new ApiMethodDefinition(
            'commerce.orders.generate_invoice', 'POST', '/api/v1/orders/{id}/generate-invoice', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.status', 'POST', '/api/v1/invoices/{id}/status', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.corrections', 'POST', '/api/v1/invoices/{id}/corrections', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.visualization', 'GET', '/api/v1/invoices/{id}/visualization', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $visualizationTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.ksef_submit', 'POST', '/api/v1/invoices/{id}/ksef-submit', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.proforma_invoices.convert', 'POST', '/api/v1/proforma-invoices/{id}/convert', 'ProformaInvoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.proforma_invoices.visualization',
            'GET',
            '/api/v1/proforma-invoices/{id}/visualization',
            'ProformaInvoices',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.cost_invoices.visualization',
            'GET',
            '/api/v1/cost-invoices/{id}/visualization',
            'CostInvoices',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.cost_invoices.import',
            'POST',
            '/api/v1/cost-invoices/import',
            'CostInvoices',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.cost_invoices.create_supplier',
            'POST',
            '/api/v1/cost-invoices/{id}/create-supplier',
            'CostInvoices',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.cost_invoices.allocatable_orders',
            'GET',
            '/api/v1/cost-invoices/{id}/allocatable-orders',
            'CostInvoices',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.cost_invoices.allocate_orders',
            'POST',
            '/api/v1/cost-invoices/{id}/allocate-orders',
            'CostInvoices',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoice_payments.allocate',
            'POST',
            '/api/v1/invoice-payments/{id}/allocate',
            'InvoicePayments',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoice_payments.settleable_documents',
            'GET',
            '/api/v1/invoice-payments/{id}/settleable-documents',
            'InvoicePayments',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.ksef.readiness', 'GET', '/api/v1/ksef/readiness', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.ksef.sync', 'POST', '/api/v1/ksef/sync', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.ksef.qr_verify', 'POST', '/api/v1/ksef/qr-verify', 'CostInvoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $workspaceOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.accounting.counterparty_snapshot',
            'GET',
            '/api/v1/accounting/counterparty-snapshot',
            'Invoices',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workspaceOnly
        ));
    }
}
