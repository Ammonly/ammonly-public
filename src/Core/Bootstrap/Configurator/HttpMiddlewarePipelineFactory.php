<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Presentation\Middleware\GuestActivityAuditMiddleware;
use App\Core\Diagnostics\ServerTimingMiddleware;
use App\Core\Security\Middleware\GlobalAuthenticationMiddleware;
use App\Core\Security\Middleware\InputSanitizerMiddleware;
use App\Core\Security\Middleware\QueryParameterGuardMiddleware;
use App\Core\Security\Middleware\ScopeResolverMiddleware;
use App\Core\Security\Middleware\SecurityHeadersMiddleware;
use App\Core\Security\Middleware\SessionSecurityMiddleware;
use App\Core\Security\Middleware\TrustedProxyMiddleware;
use App\Core\Template\Presentation\Middleware\HtmlMinifierMiddleware;
use App\Core\Translation\Middleware\LocaleDetectionMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Middleware\MaintenanceModeMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Middleware\Dispatcher\MiddlewareDispatcher;
use Yiisoft\Middleware\Dispatcher\MiddlewareFactory;
use Yiisoft\Session\SessionMiddleware;

/**
 * Assembles the ordered PSR-15 HTTP middleware pipeline for incoming web and API requests.
 */
final readonly class HttpMiddlewarePipelineFactory
{
    public function __construct(
        private SecurityHeadersMiddleware $securityHeadersMiddleware,
        private HtmlMinifierMiddleware $htmlMinifierMiddleware,
        private InputSanitizerMiddleware $inputSanitizerMiddleware,
        private QueryParameterGuardMiddleware $queryParameterGuardMiddleware,
        private SessionMiddleware $sessionMiddleware,
        private SessionSecurityMiddleware $sessionSecurityMiddleware,
        private LocaleDetectionMiddleware $localeDetectionMiddleware,
        private GlobalAuthenticationMiddleware $globalAuthenticationMiddleware,
        private ?ServerTimingMiddleware $serverTimingMiddleware = null,
        private ?MaintenanceModeMiddleware $maintenanceMiddleware = null,
        private ?GuestActivityAuditMiddleware $guestActivityAuditMiddleware = null,
        private ?AppTier $activeTier = null,
    ) {
    }

    /**
     * Creates a configured Yii3 MiddlewareDispatcher for the active container and profile scope.
     */
    public function createDispatcher(ContainerInterface $container): MiddlewareDispatcher
    {
        $middlewareFactory = new MiddlewareFactory($container);
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();
        $defaultScope = match ($tier->value) {
            ScopeResolverMiddleware::SCOPE_PANEL => ScopeResolverMiddleware::SCOPE_PANEL,
            ScopeResolverMiddleware::SCOPE_CRM   => ScopeResolverMiddleware::SCOPE_CRM,
            default                              => $tier->value,
        };
        $scopeMiddleware = new ScopeResolverMiddleware($defaultScope);
        $trustedProxyMiddleware = TrustedProxyMiddleware::fromEnvironment();

        $middlewares = [
            fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $trustedProxyMiddleware->process($r, $h),
            fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $this->securityHeadersMiddleware->process($r, $h),
        ];

        if ($this->maintenanceMiddleware !== null) {
            $maintenance = $this->maintenanceMiddleware;
            $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $maintenance->process($r, $h);
        }

        if ($this->serverTimingMiddleware !== null) {
            $serverTiming = $this->serverTimingMiddleware;
            $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $serverTiming->process($r, $h);
        }

        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $this->htmlMinifierMiddleware->process($r, $h);
        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $this->inputSanitizerMiddleware->process($r, $h);
        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $this->queryParameterGuardMiddleware->process($r, $h);
        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $this->sessionMiddleware->process($r, $h);
        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $this->sessionSecurityMiddleware->process($r, $h);
        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $scopeMiddleware->process($r, $h);
        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $this->localeDetectionMiddleware->process($r, $h);
        $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
            $this->globalAuthenticationMiddleware->process($r, $h);
        if ($this->guestActivityAuditMiddleware !== null) {
            $guestAudit = $this->guestActivityAuditMiddleware;
            $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $guestAudit->process($r, $h);
        }

        return (new MiddlewareDispatcher($middlewareFactory))->withMiddlewares($middlewares);
    }
}
