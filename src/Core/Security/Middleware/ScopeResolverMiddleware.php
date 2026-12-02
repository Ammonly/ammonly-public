<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Scope Resolver PSR-15 Middleware.
 *
 * Deterministically resolves the active architectural scope from the request tier attribute
 * or URL path prefix and injects it as the `app_scope` request attribute.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class ScopeResolverMiddleware implements MiddlewareInterface
{
    public const string REQUEST_ATTRIBUTE = 'app_scope';
    public const string SCOPE_PANEL = 'panel';
    public const string SCOPE_HELPDESK = 'helpdesk';
    public const string SCOPE_CRM = 'crm';
    public const string SCOPE_SHOP = 'shop';

    /** Compatibility scope aliases retained for legacy Bootstrap/Engine callers. */
    public const string SCOPE_ADMIN = 'admin';
    public const string SCOPE_USER = 'user';

    /**
     * ScopeResolverMiddleware constructor.
     *
     * @param string $defaultScope Fallback scope from active profile.
     */
    public function __construct(
        private string $defaultScope = self::SCOPE_ADMIN,
    ) {
    }

    /**
     * Resolves scope from tier attribute or URL prefix and sets request attribute.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $scope = $this->resolveScope($request);
        $enrichedRequest = $request->withAttribute(self::REQUEST_ATTRIBUTE, $scope);

        return $handler->handle($enrichedRequest);
    }

    private function resolveScope(ServerRequestInterface $request): string
    {
        $tierAttr = $request->getAttribute('tier');
        if ($tierAttr instanceof AppTier) {
            return $this->mapTierToScope($tierAttr);
        }
        if (is_string($tierAttr) && $tierAttr !== '') {
            $tier = AppTier::tryFromProfile($tierAttr);
            if ($tier !== null) {
                return $this->mapTierToScope($tier);
            }
        }

        return $this->resolveScopeFromSegment(strtolower($request->getUri()->getPath()));
    }

    private function mapTierToScope(AppTier $tier): string
    {
        return match ($tier->value) {
            self::SCOPE_PANEL => self::SCOPE_ADMIN,
            self::SCOPE_CRM   => self::SCOPE_USER,
            default           => $tier->value,
        };
    }

    private function resolveScopeFromSegment(string $path): string
    {
        $segments = explode('/', ltrim($path, '/'), 2);
        $firstSegment = $segments[0] ?? '';

        return match (true) {
            $firstSegment === self::SCOPE_PANEL || $firstSegment === self::SCOPE_ADMIN => self::SCOPE_ADMIN,
            $firstSegment === self::SCOPE_CRM || $firstSegment === self::SCOPE_USER || $firstSegment === 'client'
                => self::SCOPE_USER,
            $firstSegment !== '' && AppTier::tryFromProfile($firstSegment) !== null
                => $this->mapTierToScope(AppTier::fromProfile($firstSegment)),
            default => $this->defaultScope,
        };
    }
}
