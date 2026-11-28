<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Interface for modular domain route dispatchers.
 *
 * Each dispatcher handles a cohesive set of routes for a specific subsystem or domain.
 */
interface ModuleRouteDispatcherInterface
{
    /**
     * Checks if this dispatcher can handle the given path.
     *
     * @param string $path HTTP request URI path.
     * @return bool True if this dispatcher matches the path.
     */
    public function canDispatch(string $path): bool;

    /**
     * Dispatches the request and returns the HTTP response.
     *
     * @param string $path HTTP request URI path.
     * @param ServerRequestInterface $request HTTP server request.
     * @return ResponseInterface|null Handled response or null if passed through.
     */
    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface;
}
