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
        $crmErpTiers = array_values(array_filter(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isPanel() && !$t->isHelpdesk() && !$t->isShop()
        ));
        $panelAndCrm = [AppTier::from('panel'), ...$crmErpTiers];
        $crmOnly     = $crmErpTiers;

        self::registerTaxMethods($catalog, $panelAndCrm);
        self::registerDiscountMethods($catalog, $panelAndCrm);
        self::registerCurrencyMethods($catalog, $panelAndCrm);
        self::registerPricingAndQuoteMethods($catalog, $panelAndCrm, $crmOnly);
        self::registerInvoiceMethods($catalog, $crmOnly);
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
            'commerce.currencies.sync_nbp', 'POST', '/api/v1/currencies/sync-nbp', 'Currencies',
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
            'commerce.currencies.code.history', 'GET', '/api/v1/currencies/{code}/history', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.detail', 'GET', '/api/v1/currencies/{code}', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.currencies.code.delete', 'DELETE', '/api/v1/currencies/{code}', 'Currencies',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $panelAndCrm
     * @param list<AppTier> $crmOnly
     */
    private static function registerPricingAndQuoteMethods(
        ApiMethodCatalog $catalog,
        array $panelAndCrm,
        array $crmOnly
    ): void {
        $catalog->register(new ApiMethodDefinition(
            'commerce.user_pricing.taxes', 'GET', '/api/v1/user/pricing/taxes', 'Pricing',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $panelAndCrm
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.user_pricing.discounts', 'GET', '/api/v1/user/pricing/discounts', 'Pricing',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $panelAndCrm
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.inventory.calculate', 'POST', '/api/v1/inventory/calculate', 'Inventory',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.quotes.convert', 'POST', '/api/v1/quotes/convert-to-order', 'Quotes',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.inquiries.convert', 'POST', '/api/v1/inquiries/{id}/convert-to-opportunity', 'Inquiries',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.carts.convert', 'POST', '/api/v1/carts/{id}/convert/{target}', 'Carts',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
    }

    /**
     * @param list<AppTier> $crmOnly
     */
    private static function registerInvoiceMethods(ApiMethodCatalog $catalog, array $crmOnly): void
    {
        $visualizationTiers = AppTier::cases();
        $catalog->register(new ApiMethodDefinition(
            'commerce.orders.generate_invoice', 'POST', '/api/v1/orders/{id}/generate-invoice', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.status', 'POST', '/api/v1/invoices/{id}/status', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.corrections', 'POST', '/api/v1/invoices/{id}/corrections', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.visualization', 'GET', '/api/v1/invoices/{id}/visualization', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $visualizationTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'commerce.invoices.ksef_submit', 'POST', '/api/v1/invoices/{id}/ksef-submit', 'Invoices',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $crmOnly
        ));
    }
}
