<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Domain\Contract\TierCmsDataProviderInterface;
use App\Core\Content\Infrastructure\Repository\SqlTierCmsDataRepository;
use App\Core\Content\Presentation\Web\TierCmsWebController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder;
use App\Core\Seo\Application\Service\SiteIdentitySchemaBuilder;
use App\Core\Seo\Application\Service\TierSeoPublisherResolver;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use App\Core\Tier\Domain\Model\{AppTier, TierCapability};
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Tier-isolated Web Route Dispatcher enabling predefined CMS Menu Views (Blog, Knowledge Base Hub,
 * FAQ Accordion, Contact Card, Directory Cards, Landing Canvas, Tagged & Archived items)
 * across authenticated backoffice/portal tiers (`panel`, `helpdesk`, `crm`) and custom tiers (`Tier 5..N`).
 */
final readonly class TierCmsRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const array RESERVED_PREFIXES = [
        'api', 'htmx', 'assets', 'auth', 'login', 'logout', 'install', 'health', 'system',
    ];

    /**
     * @param \Closure(AppTier): TierCmsDataProviderInterface    $providerFactory
     * @param \Closure(AppTier): ?ViewTemplateResolverService    $templateResolverFactory
     * @param \Closure(AppTier): ?TierShellTemplateResolver      $shellResolverFactory
     * @param \Closure(AppTier): ?KnowledgeGraphSchemaBuilder    $schemaBuilderFactory
     */
    public function __construct(
        private \Closure $providerFactory,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private PermissionContextFactory $contextFactory,
        private MiddlewareInterface $authMiddleware,
        private ?PermissionGuard $permissionGuard = null,
        private ?\Closure $templateResolverFactory = null,
        private ?\Closure $shellResolverFactory = null,
        private ?string $appProfile = null,
        private ?\Closure $schemaBuilderFactory = null,
        private ?\Closure $identitySchemaFactory = null,
    ) {
    }

    public static function fromRouteDispatcher(BootstrapRouteDispatcher $d): self
    {
        $pdo = $d->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();
        $twig = $d->twig ?? throw new \InvalidArgumentException('TwigEnvironment is required.');

        return new self(
            providerFactory: static fn(AppTier $t): TierCmsDataProviderInterface =>
                new SqlTierCmsDataRepository($pdo, $t, null, $d->resolvePermissionGuard()),
            twig: $twig,
            responseFactory: $d->psr17Factory,
            contextFactory: $d->contextFactory,
            authMiddleware: $d->authMiddleware,
            permissionGuard: $d->resolvePermissionGuard(),
            templateResolverFactory: static fn(AppTier $t): ViewTemplateResolverService =>
                new ViewTemplateResolverService(new SqlViewTemplateRepository($pdo, $t->prefix())),
            shellResolverFactory: static fn(AppTier $t): TierShellTemplateResolver =>
                new TierShellTemplateResolver($pdo, null, $t),
            appProfile: $d->appProfile,
            schemaBuilderFactory: static fn(AppTier $t): KnowledgeGraphSchemaBuilder =>
                TierSeoPublisherResolver::createSchemaBuilder($pdo, $t),
            identitySchemaFactory: static fn(AppTier $t): SiteIdentitySchemaBuilder =>
                TierSeoPublisherResolver::createSiteIdentityBuilder($pdo, $t),
        );
    }

    public function canDispatch(string $path): bool
    {
        $clean = trim($path, '/');
        if ($clean === '' || $clean === 'dashboard') {
            return false;
        }
        $first = strtolower(explode('/', $clean, 2)[0]);

        return !in_array($first, self::RESERVED_PREFIXES, true);
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $activeTier = ActiveTierRequestResolver::resolve($request, $this->appProfile);
        if (($method !== 'GET' && $method !== 'HEAD') || $this->isStandaloneStorefrontTier($activeTier)) {
            return null;
        }

        $provider = ($this->providerFactory)($activeTier);
        $basePrefix = '/' . $activeTier->folderName();
        $norm = $this->normalizeTierPath($path, $basePrefix);
        $probeCtx = ['is_authenticated' => true, 'user_id' => 1];
        $hierRouter = new CategoryHierarchyRouter($provider, $provider, $basePrefix);
        $hasCmsMatch = $this->matchesAnyCmsRoute($norm, $path, $basePrefix, $provider, $hierRouter, $probeCtx);
        if (!$hasCmsMatch) {
            return null;
        }

        return $this->authMiddleware->process(
            $request,
            new class(
                $activeTier, $norm, $path, $basePrefix, $provider, $hierRouter,
                $this->twig, $this->responseFactory, $this->contextFactory,
                $this->permissionGuard, $this->templateResolverFactory,
                $this->shellResolverFactory, $this->schemaBuilderFactory, $this->identitySchemaFactory
            ) implements RequestHandlerInterface {
                public function __construct(
                    private readonly AppTier $tier,
                    private readonly string $norm,
                    private readonly string $rawPath,
                    private readonly string $basePrefix,
                    private readonly TierCmsDataProviderInterface $provider,
                    private readonly CategoryHierarchyRouter $hierRouter,
                    private readonly TwigEnvironment $twig,
                    private readonly ResponseFactoryInterface $psr17,
                    private readonly PermissionContextFactory $ctxFactory,
                    private readonly ?PermissionGuard $guard,
                    private readonly ?\Closure $tplFactory,
                    private readonly ?\Closure $shellFactory,
                    private readonly ?\Closure $schemaFactory,
                    private readonly ?\Closure $identityFactory = null,
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $ctx = $this->ctxFactory->createFromRequest($req);
                    if (
                        $this->guard === null
                        || !$ctx->isAuthenticated()
                        || $ctx->actorTierId !== $this->tier->tierId()
                    ) {
                        return $this->psr17->createResponse(403);
                    }
                    $visitorCtx = [
                        'is_authenticated'   => true,
                        'user_id'            => $ctx->actorUserId,
                        'company_id'         => $ctx->actorCompanyId,
                        'permission_context' => $ctx,
                    ];
                    $route = $this->provider->resolveByPathOrUrl($this->rawPath, '*', $visitorCtx)
                        ?? $this->provider->resolveByPathOrUrl($this->norm, '*', $visitorCtx);
                    $modToCheck = $route?->moduleName();
                    if (
                        $modToCheck !== null
                        && $modToCheck !== ''
                        && !in_array($modToCheck, ['cms_pages', 'pages'], true)
                        && !$this->guard->canView($ctx, $modToCheck)
                    ) {
                        return $this->psr17->createResponse(403);
                    }

                    $shell = $this->shellFactory !== null ? ($this->shellFactory)($this->tier) : null;
                    $userCode = $this->resolveUserShellPreference($req, $ctx->actorUserId, $shell);
                    $resolvedShell = $shell?->resolveActiveShell($userCode, $route?->templateId());
                    $shellTwig = is_array($resolvedShell)
                        ? $resolvedShell['main_twig_template']
                        : 'layouts/admin_main.twig';
                    if (is_array($resolvedShell)) {
                        $this->syncLoaderShell($resolvedShell);
                    }
                    $tplResolver = $this->tplFactory !== null ? ($this->tplFactory)($this->tier) : null;
                    $schemaBuilder = $this->schemaFactory !== null ? ($this->schemaFactory)($this->tier) : null;
                    $identityBuilder = $this->identityFactory !== null ? ($this->identityFactory)($this->tier) : null;
                    $webCtrl = new TierCmsWebController(
                        $this->provider, $this->twig, $this->psr17, $this->tier,
                        $tplResolver, $this->hierRouter, $schemaBuilder, $shellTwig, $identityBuilder
                    );
                    $cmsDispatcher = new CmsMenuRouteDispatcher(
                        $webCtrl, $this->psr17, $this->provider, $this->hierRouter,
                        $this->provider, null, $this->basePrefix
                    );
                    $enrichedReq = $req->withAttribute('visitor_context', $visitorCtx)
                        ->withAttribute('permission_context', $ctx)
                        ->withAttribute('base_path', $this->basePrefix);
                    $fallback = new \App\Core\Theme\Application\Service\ThemeRenderFallbackService(
                        $this->twig,
                        null,
                        null,
                        null,
                        $this->tier->value
                    );

                    return $fallback->executeWithFallback(
                        $enrichedReq,
                        fn(ServerRequestInterface $r): ResponseInterface => $cmsDispatcher->dispatchDynamicRoute(
                            $this->norm, $this->rawPath, $this->basePrefix, $r, '*', ucfirst($this->tier->value)
                        ) ?? $this->psr17->createResponse(404)
                    ) ?? $this->psr17->createResponse(404);
                }

                private function resolveUserShellPreference(
                    ServerRequestInterface $req,
                    int $userId,
                    ?TierShellTemplateResolver $shell,
                ): ?string {
                    $tier = $this->tier->value;
                    $q = $req->getQueryParams();
                    $queryVal = $q['theme'] ?? ($q['ui_theme'] ?? null);
                    $cookieVal = \App\Core\Theme\Domain\Contract\UiPreferencesContract::readTierCookie(
                        $req->getCookieParams(),
                        \App\Core\Theme\Domain\Contract\UiPreferencesContract::COOKIE_THEME,
                        $tier
                    );
                    foreach ([$queryVal, $cookieVal] as $cand) {
                        if (
                            is_string($cand)
                            && trim($cand) !== ''
                            && \App\Core\Theme\Domain\Contract\UiPreferencesContract::isValidTheme($cand, $tier)
                        ) {
                            return strtolower(trim($cand));
                        }
                    }

                    return ($userId > 0 && $shell !== null) ? $shell->loadUserPreferredTemplate($userId) : null;
                }

                /** @param array<string, mixed> $resolvedShell */
                private function syncLoaderShell(array $resolvedShell): void
                {
                    $loader = $this->twig->getLoader();
                    if ($loader instanceof \App\Core\Theme\Infrastructure\Twig\ThemeAwareFilesystemLoader) {
                        $pkg = strtolower((string) ($resolvedShell['package_code'] ?? ''));
                        $slug = (string) ($resolvedShell['theme_slug'] ?? '');
                        $loader->setShellSlugOverride(str_starts_with($pkg, 'imported_') ? $slug : null);
                    }
                }
            }
        );
    }

    /** @param array<string, mixed> $probeCtx */
    private function matchesAnyCmsRoute(
        string $norm,
        string $rawPath,
        string $basePrefix,
        TierCmsDataProviderInterface $provider,
        CategoryHierarchyRouter $hierRouter,
        array $probeCtx,
    ): bool {
        if (
            str_starts_with($norm, '/cms/tag/')
            || str_starts_with($norm, '/cms/page/')
            || in_array($norm, ['/cms/tags', '/cms/search', '/cms/featured'], true)
            || str_starts_with($norm, '/cms/archive')
            || preg_match('#^/cms/contact/\d+/vcard$#', $norm) === 1
        ) {
            return true;
        }
        if ($provider->resolveByPathOrUrl($rawPath, '*', $probeCtx) !== null
            || $provider->resolveByPathOrUrl($norm, '*', $probeCtx) !== null
        ) {
            return true;
        }

        return $hierRouter->matchHierarchicalPath($rawPath, '*', $basePrefix, $probeCtx) !== null
            || $hierRouter->matchHierarchicalPath($basePrefix . $norm, '*', $basePrefix, $probeCtx) !== null;
    }

    private function normalizeTierPath(string $path, string $basePrefix): string
    {
        $clean = '/' . ltrim($path, '/');
        if ($clean === $basePrefix || $clean === $basePrefix . '/') {
            return '/';
        }

        return str_starts_with($clean, $basePrefix . '/') ? substr($clean, strlen($basePrefix)) : $clean;
    }

    private function isStandaloneStorefrontTier(AppTier $tier): bool
    {
        return !$tier->isControlPlane()
            && !$tier->hasCapability('workspace')
            && TierCapability::hasAnyWebFeature($tier->descriptor());
    }
}
