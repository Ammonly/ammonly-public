<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Main FastRoute configuration containing exclusively routes dispatched by `StaticAndFastRouteDispatcher`.
 *
 * All `/api/v1/*` domain routes are dispatched deterministically via `ApiDispatcher` route groups,
 * and module web/HTMX routes via `DomainDispatcherRegistry`.
 */

$routesApi = require __DIR__ . '/routes_api.php';
$routesModules = require __DIR__ . '/routes_modules.php';

return [
    ...$routesApi,
    ...$routesModules,
];
