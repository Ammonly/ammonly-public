<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\User\CurrentUser;

/**
 * Access Control Middleware for Guest Only Routes.
 *
 * Redirects authenticated users to /dashboard when attempting to access /login.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Middleware
 */
final readonly class GuestOnlyMiddleware implements MiddlewareInterface
{
    /**
     * GuestOnlyMiddleware constructor.
     *
     * @param CurrentUser $currentUser Current identity user service instance.
     * @param ResponseFactoryInterface $responseFactory PSR-7 Response factory.
     */
    public function __construct(
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->currentUser->isGuest()) {
            $baseAttr = $request->getAttribute('base_path');
            if ($baseAttr !== null && is_string($baseAttr)) {
                $basePath = $baseAttr;
            } else {
                $host = $request->getUri()->getHost();
                $basePath = defined('AMMONLY_APP_PROFILE')
                    ? \App\Core\Tier\Domain\Model\AppTier::fromProfile((string) AMMONLY_APP_PROFILE)->baseUri($host)
                    : (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolveTier()->baseUri($host);
            }
            $response = $this->responseFactory->createResponse(302);
            return $response->withHeader('Location', $basePath . '/dashboard');
        }

        return $handler->handle($request);
    }
}
