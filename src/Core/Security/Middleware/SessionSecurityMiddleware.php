<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SessionSecurityValidator;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Service\TierOriginIsolationPolicyEvaluator;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 Middleware rehydrating and validating session security before authentication gates.
 */
final readonly class SessionSecurityMiddleware implements MiddlewareInterface
{
    public function __construct(
        private SessionSecurityValidator $sessionSecurityValidator,
        private ?TierOriginIsolationPolicyEvaluator $originEvaluator = null,
    ) {
    }

    /** {@inheritdoc} */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $evaluator = $this->originEvaluator ?? new TierOriginIsolationPolicyEvaluator();
        $originCheck = $evaluator->evaluate(null, ClientIpResolver::isHttps($request));
        if ($originCheck['blocked']) {
            $msg = 'Dedicated subdomain routing is required by security.routing_origin_isolation_mode.';

            return (new ApiJsonResponder())->payload([
                'status'      => false,
                'success'     => false,
                'http_status' => 403,
                'code'        => 'SUBDOMAIN_ORIGIN_ISOLATION_REQUIRED',
                'error_code'  => 'SUBDOMAIN_ORIGIN_ISOLATION_REQUIRED',
                'error'       => $msg,
                'message'     => $msg,
            ], 403)->withHeader('Content-Type', 'application/json; charset=UTF-8');
        }
        $this->sessionSecurityValidator->validate($request);

        return $handler->handle($request);
    }
}
