<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Permission Context PSR-15 Middleware.
 *
 * Resolves the PermissionContext value object for the current request
 * and attaches it to request attributes under REQUEST_ATTRIBUTE.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class PermissionContextMiddleware implements MiddlewareInterface
{
    public const string REQUEST_ATTRIBUTE = 'permission_context';

    /**
     * PermissionContextMiddleware constructor.
     *
     * @param PermissionContextFactory $contextFactory Factory creating permission context.
     */
    public function __construct(
        private PermissionContextFactory $contextFactory,
    ) {
    }

    /**
     * Attaches hydrated PermissionContext to the server request.
     *
     * @param ServerRequestInterface  $request Incoming PSR-7 request.
     * @param RequestHandlerInterface $handler Downstream handler.
     * @return ResponseInterface PSR-7 response.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $context = $this->contextFactory->createFromRequest($request);
        $requestWithContext = $request->withAttribute(self::REQUEST_ATTRIBUTE, $context);

        return $handler->handle($requestWithContext);
    }
}
