<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Presentation\Middleware\GuestActivityAuditMiddleware;
use App\Core\Diagnostics\ServerTimingMiddleware;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Security\Middleware\GlobalAuthenticationMiddleware;
use App\Core\Security\Middleware\HttpFramingDesyncGuardMiddleware;
use App\Core\Security\Middleware\InputSanitizerMiddleware;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Security\Middleware\QueryParameterGuardMiddleware;
use App\Core\Security\Middleware\ScopeResolverMiddleware;
use App\Core\Security\Middleware\SecurityHeadersMiddleware;
use App\Core\Security\Middleware\SessionMutationCsrfGuardMiddleware;
use App\Core\Security\Middleware\SessionSecurityMiddleware;
use App\Core\Security\Middleware\TrustedProxyMiddleware;
use App\Core\Security\Twig\TwigPermissionExtension;
use App\Core\Template\Presentation\Middleware\HtmlMinifierMiddleware;
use App\Core\Translation\Middleware\LocaleDetectionMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Middleware\MaintenanceModeMiddleware;
use App\Core\Updater\Middleware\OfflineModeMiddleware;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Middleware\Dispatcher\MiddlewareDispatcher;
use Yiisoft\Middleware\Dispatcher\MiddlewareFactory;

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
        private MiddlewareInterface $sessionMiddleware,
        private SessionSecurityMiddleware $sessionSecurityMiddleware,
        private LocaleDetectionMiddleware $localeDetectionMiddleware,
        private GlobalAuthenticationMiddleware $globalAuthenticationMiddleware,
        private ?ServerTimingMiddleware $serverTimingMiddleware = null,
        private ?MaintenanceModeMiddleware $maintenanceMiddleware = null,
        private ?GuestActivityAuditMiddleware $guestActivityAuditMiddleware = null,
        private ?AppTier $activeTier = null,
        private ?OfflineModeMiddleware $offlineModeMiddleware = null,
    ) {
    }

    public function withOfflineModeMiddleware(?OfflineModeMiddleware $offlineModeMiddleware): self
    {
        return new self(
            $this->securityHeadersMiddleware,
            $this->htmlMinifierMiddleware,
            $this->inputSanitizerMiddleware,
            $this->queryParameterGuardMiddleware,
            $this->sessionMiddleware,
            $this->sessionSecurityMiddleware,
            $this->localeDetectionMiddleware,
            $this->globalAuthenticationMiddleware,
            $this->serverTimingMiddleware,
            $this->maintenanceMiddleware,
            $this->guestActivityAuditMiddleware,
            $this->activeTier,
            $offlineModeMiddleware,
        );
    }

    /**
     * Creates a configured Yii3 MiddlewareDispatcher for the active container and profile scope.
     */
    public function createDispatcher(ContainerInterface $container): MiddlewareDispatcher
    {
        $middlewareFactory = new MiddlewareFactory($container);
        $tier = $this->activeTier ?? (new TierPrefixResolver())->resolveTier();
        $defaultScope = match ($tier->value) {
            ScopeResolverMiddleware::SCOPE_PANEL     => ScopeResolverMiddleware::SCOPE_PANEL,
            ScopeResolverMiddleware::SCOPE_WORKSPACE => ScopeResolverMiddleware::SCOPE_WORKSPACE,
            default                                  => $tier->value,
        };
        $scopeMiddleware = new ScopeResolverMiddleware($defaultScope);
        $framingGuard = new HttpFramingDesyncGuardMiddleware();
        $trustedProxyMiddleware = TrustedProxyMiddleware::fromEnvironment();

        $middlewares = [
            fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $framingGuard->process($r, $h),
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
        if ($container->has(PermissionContextFactory::class)) {
            $ctxFactory = $container->get(PermissionContextFactory::class);
            $twigPermExt = $container->has(TwigPermissionExtension::class)
                ? $container->get(TwigPermissionExtension::class)
                : null;
            if ($ctxFactory instanceof PermissionContextFactory) {
                $permCtxMiddleware = new PermissionContextMiddleware(
                    $ctxFactory,
                    $twigPermExt instanceof TwigPermissionExtension ? $twigPermExt : null
                );
                $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                    $permCtxMiddleware->process($r, $h);
            }
        }
        $sessionCsrfGuard = SessionMutationCsrfGuardMiddleware::fromContainer($container);
        if ($sessionCsrfGuard !== null) {
            $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $sessionCsrfGuard->process($r, $h);
        }
        if ($this->offlineModeMiddleware !== null) {
            $offline = $this->offlineModeMiddleware;
            $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $offline->process($r, $h);
        }
        if ($this->guestActivityAuditMiddleware !== null) {
            $guestAudit = $this->guestActivityAuditMiddleware;
            $middlewares[] = fn(ServerRequestInterface $r, RequestHandlerInterface $h): ResponseInterface =>
                $guestAudit->process($r, $h);
        }

        return (new MiddlewareDispatcher($middlewareFactory))->withMiddlewares($middlewares);
    }
}
