<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SessionSecurityValidator;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Service\TierOriginIsolationPolicyEvaluator;
use Nyholm\Psr7\Factory\Psr17Factory;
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
            $res = (new Psr17Factory())->createResponse(403)
                ->withHeader('Content-Type', 'application/json; charset=UTF-8');
            $res->getBody()->write((string) json_encode([
                'status'  => false,
                'code'    => 'SUBDOMAIN_ORIGIN_ISOLATION_REQUIRED',
                'message' => 'Dedicated subdomain routing is required by security.routing_origin_isolation_mode.',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $res;
        }
        $this->sessionSecurityValidator->validate($request);

        return $handler->handle($request);
    }
}
