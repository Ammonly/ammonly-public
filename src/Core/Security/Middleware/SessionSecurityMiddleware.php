<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SessionSecurityValidator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 Middleware rehydrating and validating session security before authentication gates.
 *
 * Runs immediately downstream of SessionMiddleware in the HTTP pipeline:
 * - Rehydrates CurrentUser from active session storage.
 * - Enforces session idle timeout and impersonation expiration.
 * - Strictly enforces tier binding, invalidating cross-tier sessions immediately.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class SessionSecurityMiddleware implements MiddlewareInterface
{
    /**
     * SessionSecurityMiddleware constructor.
     *
     * @param SessionSecurityValidator $sessionSecurityValidator Active session security validator.
     */
    public function __construct(
        private SessionSecurityValidator $sessionSecurityValidator
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $this->sessionSecurityValidator->validate($request);

        return $handler->handle($request);
    }
}
