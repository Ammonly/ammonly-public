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

    private const string PREFIX_PANEL = '/panel/';
    private const string PREFIX_HELPDESK = '/helpdesk/';
    private const string PREFIX_CRM = '/crm/';
    private const string PREFIX_SHOP = '/shop/';
    private const string PREFIX_ADMIN_COMPAT = '/admin/';
    private const string PREFIX_USER_COMPAT = '/user/';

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

        $path = strtolower($request->getUri()->getPath());

        return match (true) {
            str_starts_with($path, self::PREFIX_PANEL),
            str_starts_with($path, self::PREFIX_ADMIN_COMPAT) => self::SCOPE_ADMIN,
            str_starts_with($path, self::PREFIX_HELPDESK) => self::SCOPE_HELPDESK,
            str_starts_with($path, self::PREFIX_CRM),
            str_starts_with($path, self::PREFIX_USER_COMPAT) => self::SCOPE_USER,
            str_starts_with($path, self::PREFIX_SHOP) => self::SCOPE_SHOP,
            default => $this->resolveScopeFromSegment($path),
        };
    }

    private function mapTierToScope(AppTier $tier): string
    {
        return match ($tier) {
            AppTier::crm()      => self::SCOPE_USER,
            AppTier::helpdesk() => self::SCOPE_HELPDESK,
            AppTier::shop()     => self::SCOPE_SHOP,
            AppTier::panel()    => self::SCOPE_ADMIN,
            default             => self::SCOPE_USER,
        };
    }

    private function resolveScopeFromSegment(string $path): string
    {
        $segments = explode('/', ltrim($path, '/'), 2);
        $firstSegment = $segments[0] ?? '';

        return match ($firstSegment) {
            self::SCOPE_PANEL, self::SCOPE_ADMIN => self::SCOPE_ADMIN,
            self::SCOPE_HELPDESK => self::SCOPE_HELPDESK,
            self::SCOPE_SHOP => self::SCOPE_SHOP,
            self::SCOPE_CRM, self::SCOPE_USER, 'client' => self::SCOPE_USER,
            default => $this->defaultScope,
        };
    }
}
