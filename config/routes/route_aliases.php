<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative map of legacy and tier-scoped URL aliases to canonical route paths.
 *
 * @return array<string, string>
 */
$taxRoute = '/settings/tax';
$discountRoute = '/settings/discount';
$currenciesRoute = '/settings/currencies';
$dataMappingRoute = '/settings/data-mapping';
$accessRoute = '/system/access';
$impersonationPanelRoute = '/impersonation/panel';
$impersonationSearchRoute = '/impersonation/search';
$impersonationSaveRoute = '/impersonation/save';
$debuggingRoute = '/system/debugging';

return [
    // Taxes settings aliases
    '/settings/taxes'            => $taxRoute,
    '/settings/taxes/'           => $taxRoute,
    '/admin/settings/taxes'      => $taxRoute,
    '/admin/settings/taxes/'     => $taxRoute,
    '/panel/settings/taxes'      => $taxRoute,
    '/panel/settings/taxes/'     => $taxRoute,
    '/platform/settings/taxes'   => $taxRoute,
    '/platform/settings/taxes/'  => $taxRoute,
    '/tenant/settings/taxes'     => $taxRoute,
    '/tenant/settings/taxes/'    => $taxRoute,
    '/user/settings/taxes'       => $taxRoute,
    '/user/settings/taxes/'      => $taxRoute,

    // Discounts settings aliases
    '/settings/discounts'            => $discountRoute,
    '/settings/discounts/'           => $discountRoute,
    '/admin/settings/discounts'      => $discountRoute,
    '/admin/settings/discounts/'     => $discountRoute,
    '/panel/settings/discounts'      => $discountRoute,
    '/panel/settings/discounts/'     => $discountRoute,
    '/platform/settings/discounts'   => $discountRoute,
    '/platform/settings/discounts/'  => $discountRoute,
    '/tenant/settings/discounts'     => $discountRoute,
    '/tenant/settings/discounts/'    => $discountRoute,
    '/user/settings/discounts'       => $discountRoute,
    '/user/settings/discounts/'      => $discountRoute,

    // Currencies settings aliases
    '/settings/currencies'            => $currenciesRoute,
    '/settings/currencies/'           => $currenciesRoute,
    '/admin/settings/currencies'      => $currenciesRoute,
    '/admin/settings/currencies/'     => $currenciesRoute,
    '/panel/settings/currencies'      => $currenciesRoute,
    '/panel/settings/currencies/'     => $currenciesRoute,
    '/platform/settings/currencies'   => $currenciesRoute,
    '/platform/settings/currencies/'  => $currenciesRoute,
    '/tenant/settings/currencies'     => $currenciesRoute,
    '/tenant/settings/currencies/'    => $currenciesRoute,
    '/user/settings/currencies'       => $currenciesRoute,
    '/user/settings/currencies/'      => $currenciesRoute,

    // Data mapping settings aliases
    '/settings/data-mapping'            => $dataMappingRoute,
    '/settings/data-mapping/'           => $dataMappingRoute,
    '/admin/settings/data-mapping'      => $dataMappingRoute,
    '/admin/settings/data-mapping/'     => $dataMappingRoute,
    '/panel/settings/data-mapping'      => $dataMappingRoute,
    '/panel/settings/data-mapping/'     => $dataMappingRoute,
    '/platform/settings/data-mapping'   => $dataMappingRoute,
    '/platform/settings/data-mapping/'  => $dataMappingRoute,
    '/tenant/settings/data-mapping'     => $dataMappingRoute,
    '/tenant/settings/data-mapping/'    => $dataMappingRoute,
    '/user/settings/data-mapping'       => $dataMappingRoute,
    '/user/settings/data-mapping/'      => $dataMappingRoute,

    // Access control matrix aliases
    '/admin/system/access'       => $accessRoute,
    '/admin/system/access/'      => $accessRoute,
    '/panel/system/access'       => $accessRoute,
    '/panel/system/access/'      => $accessRoute,
    '/platform/system/access'    => $accessRoute,
    '/platform/system/access/'   => $accessRoute,
    '/tenant/system/access'      => $accessRoute,
    '/tenant/system/access/'     => $accessRoute,
    '/user/system/access'        => $accessRoute,
    '/user/system/access/'       => $accessRoute,
    '/system/access/admin'       => '/settings/access/admin',
    '/system/access/admin/'      => '/settings/access/admin',
    '/system/access/user'        => '/settings/access/user',
    '/system/access/user/'       => '/settings/access/user',
    '/system/access/rules-drawer' => '/settings/access/rules-drawer',
    '/system/access/rules/drawer' => '/settings/access/rules-drawer',

    // Impersonation aliases
    '/system/impersonation'                        => $impersonationPanelRoute,
    '/system/impersonation/'                       => $impersonationPanelRoute,
    '/settings/impersonation'                      => $impersonationPanelRoute,
    '/settings/impersonation/'                     => $impersonationPanelRoute,
    '/admin/system/impersonation'                  => $impersonationPanelRoute,
    '/admin/system/impersonation/'                 => $impersonationPanelRoute,
    '/panel/system/impersonation'                  => $impersonationPanelRoute,
    '/panel/system/impersonation/'                 => $impersonationPanelRoute,
    '/platform/system/impersonation'               => $impersonationPanelRoute,
    '/platform/system/impersonation/'              => $impersonationPanelRoute,
    '/tenant/system/impersonation'                 => $impersonationPanelRoute,
    '/tenant/system/impersonation/'                => $impersonationPanelRoute,
    '/user/system/impersonation'                   => $impersonationPanelRoute,
    '/user/system/impersonation/'                  => $impersonationPanelRoute,
    '/system/impersonation/search-users'           => $impersonationSearchRoute,
    '/settings/impersonation/search-users'         => $impersonationSearchRoute,
    '/admin/system/impersonation/search-users'     => $impersonationSearchRoute,
    '/panel/system/impersonation/search-users'     => $impersonationSearchRoute,
    '/platform/system/impersonation/search-users'  => $impersonationSearchRoute,
    '/tenant/system/impersonation/search-users'    => $impersonationSearchRoute,
    '/user/system/impersonation/search-users'      => $impersonationSearchRoute,
    '/system/impersonation/save'                   => $impersonationSaveRoute,
    '/settings/impersonation/save'                 => $impersonationSaveRoute,
    '/admin/system/impersonation/save'             => $impersonationSaveRoute,
    '/panel/system/impersonation/save'             => $impersonationSaveRoute,
    '/platform/system/impersonation/save'          => $impersonationSaveRoute,
    '/tenant/system/impersonation/save'            => $impersonationSaveRoute,
    '/user/system/impersonation/save'              => $impersonationSaveRoute,

    // Translations & languages aliases
    '/system/translations'           => '/system/languages',
    '/system/translations/'          => '/system/languages',
    '/admin/system/translations'     => '/admin/system/languages',
    '/admin/system/translations/'    => '/admin/system/languages',
    '/panel/system/translations'     => '/panel/system/languages',
    '/panel/system/translations/'    => '/panel/system/languages',
    '/platform/system/translations'  => '/platform/system/languages',
    '/platform/system/translations/' => '/platform/system/languages',
    '/tenant/system/translations'    => '/tenant/system/languages',
    '/tenant/system/translations/'   => '/tenant/system/languages',
    '/user/system/translations'      => '/user/system/languages',
    '/user/system/translations/'     => '/user/system/languages',

    // Template plugins consolidated alias (#1082 -> #1081)
    '/system/plugins'            => '/system/widgets-layout',
    '/system/plugins/'           => '/system/widgets-layout',
    '/panel/system/plugins'      => '/panel/system/widgets-layout',
    '/panel/system/plugins/'     => '/panel/system/widgets-layout',

    // Debugging aliases
    '/admin/system/debugging'     => $debuggingRoute,
    '/admin/system/debugging/'    => $debuggingRoute,
    '/panel/system/debugging'     => $debuggingRoute,
    '/panel/system/debugging/'    => $debuggingRoute,
    '/platform/system/debugging'  => $debuggingRoute,
    '/platform/system/debugging/' => $debuggingRoute,
    '/tenant/system/debugging'    => $debuggingRoute,
    '/tenant/system/debugging/'   => $debuggingRoute,
    '/user/system/debugging'      => $debuggingRoute,
    '/user/system/debugging/'     => $debuggingRoute,
];
