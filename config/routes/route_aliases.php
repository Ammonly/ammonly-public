<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative map of canonical and Control-Plane-scoped URL aliases to canonical route paths.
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
    '/settings/taxes'        => $taxRoute,
    '/settings/taxes/'       => $taxRoute,
    '/panel/settings/taxes'  => $taxRoute,
    '/panel/settings/taxes/' => $taxRoute,

    // Discounts settings aliases
    '/settings/discounts'        => $discountRoute,
    '/settings/discounts/'       => $discountRoute,
    '/panel/settings/discounts'  => $discountRoute,
    '/panel/settings/discounts/' => $discountRoute,

    // Currencies settings aliases
    '/settings/currencies'        => $currenciesRoute,
    '/settings/currencies/'       => $currenciesRoute,
    '/panel/settings/currencies'  => $currenciesRoute,
    '/panel/settings/currencies/' => $currenciesRoute,

    // Data mapping settings aliases
    '/settings/data-mapping'        => $dataMappingRoute,
    '/settings/data-mapping/'       => $dataMappingRoute,
    '/panel/settings/data-mapping'  => $dataMappingRoute,
    '/panel/settings/data-mapping/' => $dataMappingRoute,

    // Access control matrix aliases
    '/panel/system/access'        => $accessRoute,
    '/panel/system/access/'       => $accessRoute,
    '/system/access/admin'        => '/settings/access/admin',
    '/system/access/admin/'       => '/settings/access/admin',
    '/system/access/user'         => '/settings/access/user',
    '/system/access/user/'        => '/settings/access/user',
    '/system/access/rules-drawer' => '/settings/access/rules-drawer',
    '/system/access/rules/drawer' => '/settings/access/rules-drawer',

    // Impersonation aliases
    '/system/impersonation'                 => $impersonationPanelRoute,
    '/system/impersonation/'                => $impersonationPanelRoute,
    '/settings/impersonation'               => $impersonationPanelRoute,
    '/settings/impersonation/'              => $impersonationPanelRoute,
    '/panel/system/impersonation'           => $impersonationPanelRoute,
    '/panel/system/impersonation/'          => $impersonationPanelRoute,
    '/system/impersonation/search-users'    => $impersonationSearchRoute,
    '/settings/impersonation/search-users'  => $impersonationSearchRoute,
    '/panel/system/impersonation/search-users' => $impersonationSearchRoute,
    '/system/impersonation/save'            => $impersonationSaveRoute,
    '/settings/impersonation/save'          => $impersonationSaveRoute,
    '/panel/system/impersonation/save'      => $impersonationSaveRoute,

    // Translations & languages aliases
    '/system/translations'        => '/system/languages',
    '/system/translations/'       => '/system/languages',
    '/panel/system/translations'  => '/panel/system/languages',
    '/panel/system/translations/' => '/panel/system/languages',

    // Template plugins consolidated alias (#1082 -> #1081)
    '/system/plugins'        => '/system/widgets-layout',
    '/system/plugins/'       => '/system/widgets-layout',
    '/panel/system/plugins'  => '/panel/system/widgets-layout',
    '/panel/system/plugins/' => '/panel/system/widgets-layout',

    // Debugging aliases
    '/panel/system/debugging'  => $debuggingRoute,
    '/panel/system/debugging/' => $debuggingRoute,
];
