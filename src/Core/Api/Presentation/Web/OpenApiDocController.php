<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Api\Application\Compiler\OpenApiSpecFilterService;
use App\Core\Api\Application\Compiler\TierApiCompilerService;
use App\Core\Api\Application\Security\OpenApiDocAccessGuard;
use App\Core\Api\Domain\Model\ActorCompiledManifest;
use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Profile\Domain\Model\Profile;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Serves Swagger UI and per-tier / per-actor filtered OpenAPI 3.1 JSON specifications.
 */
final readonly class OpenApiDocController
{
    private const string SPEC_PATH = __DIR__ . '/../../../../../resources/openapi/openapi.json';

    public function __construct(
        private ResponseFactoryInterface  $responseFactory,
        private TwigEnvironment           $twig,
        private ?Profile                  $profile = null,
        private ?TierApiCompilerService   $tierCompiler = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard          $permissionGuard = null,
    ) {
    }

    /**
     * Generates a time-bound HKDF-HMAC-SHA256 documentation access token, failing closed when unconfigured.
     */
    public static function generateDocToken(
        ?int $timestamp = null,
        string $tierScope = '*',
        int $userId = 0
    ): string {
        return OpenApiDocAccessGuard::generateToken(
            $timestamp,
            $tierScope,
            $userId
        );
    }

    /**
     * Verifies whether incoming request carries a valid signed documentation access token.
     */
    public static function hasValidDocToken(ServerRequestInterface $request): bool
    {
        return OpenApiDocAccessGuard::hasValidToken($request);
    }

    /** Checks whether the request targets an OpenAPI UI or JSON spec endpoint with a valid doc token. */
    public static function isOpenApiDocumentationRequest(ServerRequestInterface $request): bool
    {
        $path = '/' . trim($request->getUri()->getPath(), '/');
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        $tierOrAll = $tierAlt !== '' ? $tierAlt . '|all' : 'all';
        $isDocRoute = preg_match('#^(?:/(?:' . $tierAlt . '))?/api(?:/(' . $tierOrAll . '))?$#', $path) === 1
            || preg_match('#^/api/v1(?:/(' . $tierOrAll . '))?/openapi\.json$#', $path) === 1
            || preg_match('#^/api/v1/(' . $tierOrAll . ')$#', $path) === 1;

        return $isDocRoute && self::hasValidDocToken($request);
    }

    /** Builds an HMAC-signed Swagger UI documentation URL without exposing CSRF tokens in GET query strings. */
    public static function buildSignedDocUrl(
        AppTier|string $tier,
        ?string $csrfToken = null,
        ?int $timestamp = null
    ): string {
        unset($csrfToken);

        return self::buildSignedTierUrl('/panel/api/', $tier, $timestamp);
    }

    /** Builds an HMAC-signed tier root OpenAPI JSON endpoint URL without CSRF tokens in GET query strings. */
    public static function buildSignedApiEndpointUrl(
        AppTier|string $tier,
        ?string $csrfToken = null,
        ?int $timestamp = null
    ): string {
        unset($csrfToken);

        return self::buildSignedTierUrl('/api/v1/', $tier, $timestamp);
    }

    private static function buildSignedTierUrl(string $prefix, AppTier|string $tier, ?int $timestamp): string
    {
        $target = $tier instanceof AppTier ? $tier : (AppTier::tryFromProfile($tier) ?? AppTier::panel());
        $base = $prefix . $target->folderName();
        $query = self::buildSignedQuery($timestamp, $target->value);
        if ($query === '') {
            return $base;
        }

        return $base . '?' . $query;
    }

    private static function buildSignedQuery(?int $timestamp = null, string $tierScope = '*'): string
    {
        $docToken = self::generateDocToken($timestamp, $tierScope);
        if ($docToken === '') {
            return '';
        }

        return http_build_query(['doc_token' => $docToken]);
    }

    /** Serves interactive Swagger UI HTML page with multi-tier selection. */
    public function ui(?string $tierName = null, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $resolvedTierName = $tierName ?? $request?->getAttribute('tierName');
        $tierArg = is_string($resolvedTierName) ? $resolvedTierName : null;
        $denied = $this->enforceAccessGuard($request, $tierArg);
        if ($denied !== null) {
            return $denied;
        }

        $isAllTiers = $tierArg !== null && strtolower($tierArg) === 'all';
        $tier = $isAllTiers ? null : $this->resolveTier($tierArg);
        $actorTier = OpenApiDocAccessGuard::resolveActorTier($request, $this->profile?->name, $tier);
        $isPanelActor = $actorTier === null ? $isAllTiers : $actorTier->isPanel();
        $docQuerySuffix = $this->resolveDocQuerySuffix($request, $tier, $isAllTiers);
        $definitions = $this->buildTierDefinitions($docQuerySuffix, $isPanelActor ? null : $actorTier);

        if ($isAllTiers) {
            $activeSpecUrl = '/api/v1/all/openapi.json' . $docQuerySuffix;
            $activeTierCode = 'all';
            $activeTierLabel = 'All Tiers';
        } else {
            $specFolder = $tier !== null ? $tier->folderName() : 'panel';
            $activeSpecUrl = '/api/v1/' . $specFolder . '/openapi.json' . $docQuerySuffix;
            $activeTierCode = $tier !== null ? $tier->value : 'panel';
            $activeTierLabel = $tier !== null ? $tier->displayName() : 'Panel & Platform';
        }

        $response = $this->responseFactory->createResponse(200);
        $html = $this->twig->render('api/swagger.twig', [
            'specUrl'         => $activeSpecUrl,
            'definitions'     => $definitions,
            'definitionsJson' => json_encode($definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'activeTier'      => $activeTierCode,
            'activeTierName'  => $activeTierLabel,
            'docQuerySuffix'  => $docQuerySuffix,
            'isPanelActor'    => $isPanelActor,
        ]);
        $response->getBody()->write($html);

        $csp = implode('; ', [
            "default-src 'self'", "script-src 'self'",
            "style-src 'self' 'unsafe-inline'", "font-src 'self' data:", "img-src 'self' data: https: blob:",
            "connect-src 'self'", "object-src 'none'", "frame-src 'self' blob: data:",
            "frame-ancestors 'self'", "base-uri 'self'", "form-action 'self'",
        ]);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withHeader('Content-Security-Policy', $csp);
    }

    /** Serves OpenAPI JSON Specification filtered strictly according to active tier or actor manifest. */
    public function jsonSpec(?string $tierName = null, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $resolvedTierName = $tierName ?? $request?->getAttribute('tierName');
        $tierArg = is_string($resolvedTierName) ? $resolvedTierName : null;
        $denied = $this->enforceAccessGuard($request, $tierArg);
        if ($denied !== null) {
            return $denied;
        }

        $actorManifest = $request?->getAttribute('actor_compiled_manifest');
        $actorOnly = (($request?->getQueryParams() ?? [])['actor_only'] ?? '') === '1';
        if ($actorOnly && $actorManifest instanceof ActorCompiledManifest) {
            $serverUrl = AppUrlResolver::resolveTierUrl($actorManifest->tier, $request, true);
            $payload = (new OpenApiSpecFilterService())->buildForActor($actorManifest, 'Active Actor', $serverUrl);
        } else {
            $specJson = (string) file_get_contents(self::SPEC_PATH);
            $tier = $this->resolveTier($tierArg) ?? AppTier::panel();
            $payload = $tierArg === 'all' ? $specJson : $this->filterTierSpec($specJson, $tier, $request);
        }

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($payload);

        return $response->withHeader('Content-Type', 'application/json');
    }

    private function enforceAccessGuard(?ServerRequestInterface $request, ?string $requestedTier): ?ResponseInterface
    {
        return OpenApiDocAccessGuard::enforceControllerRequest(
            $request,
            $requestedTier,
            $this->contextFactory,
            $this->permissionGuard,
            $this->profile?->name,
            $this->responseFactory,
        );
    }

    /** Resolves signed documentation query suffix strictly scoped to the actor's tier. */
    private function resolveDocQuerySuffix(
        ?ServerRequestInterface $request,
        ?AppTier $tier,
        bool $isAllTiers
    ): string {
        if ($request === null) {
            return '';
        }

        $queryParams = $request->getQueryParams();
        $strictActorTier = OpenApiDocAccessGuard::resolveActorTier($request, $this->profile?->name, null);
        $actorTier = $strictActorTier ?? $tier;
        $actorUserId = OpenApiDocAccessGuard::resolveActorUserId($request);

        if (self::hasValidDocToken($request) && is_string($queryParams['doc_token'] ?? null)) {
            $incoming = trim($queryParams['doc_token']);
            $incomingScope = explode('.', $incoming)[1] ?? '';
            $canReuse = $strictActorTier === null
                || $strictActorTier->isPanel()
                || $incomingScope === $strictActorTier->value;
            $docToken = $canReuse ? $incoming : self::generateDocToken(null, $strictActorTier->value, $actorUserId);
        } else {
            $scope = OpenApiDocAccessGuard::resolveSessionTokenScope($actorTier, $tier, $isAllTiers);
            $docToken = $scope !== '' ? self::generateDocToken(null, $scope, $actorUserId) : '';
        }

        if ($docToken === '') {
            return '';
        }

        return '?' . http_build_query(['doc_token' => $docToken]);
    }

    /** @return list<array{url: string, name: string, code: string, description: string}> */
    private function buildTierDefinitions(string $s = '', ?AppTier $restrictToTier = null): array
    {
        $all = [
            ['url' => "/api/v1/panel/openapi.json{$s}", 'name' => 'Tier 1: Panel & Platform API', 'code' => 'panel',
                'description' => 'Platform administration, security, audit, identity and engine topology'],
            ['url' => "/api/v1/helpdesk/openapi.json{$s}", 'name' => 'Tier 2: Helpdesk API', 'code' => 'helpdesk',
                'description' => 'Customer service, ticketing, communication, webmail, and support'],
            ['url' => "/api/v1/crm/openapi.json{$s}", 'name' => 'Tier 3: CRM API', 'code' => 'crm',
                'description' => 'Operational SaaS CRM, sales, quotes, inventory, taxes, and accounting'],
            ['url' => "/api/v1/shop/openapi.json{$s}", 'name' => 'Tier 4: Storefront & Shop API', 'code' => 'shop',
                'description' => 'Public storefront catalog, shopping cart, checkout and customer orders'],
        ];
        foreach (AppTier::cases() as $t) {
            if (!in_array($t->value, ['panel', 'helpdesk', 'crm', 'shop'], true)) {
                $f = $t->folderName();
                $all[] = ['url' => "/api/v1/{$f}/openapi.json{$s}", 'name' => "Tier {$t->tierId()}: {$t->label()} API",
                    'code' => $t->value, 'description' => $t->description()];
            }
        }
        $all[] = ['url' => "/api/v1/all/openapi.json{$s}", 'name' => 'Global Complete Specification', 'code' => 'all',
            'description' => 'Unified full specification across all tiers'];
        if ($restrictToTier === null) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            static fn(array $def): bool => $def['code'] === $restrictToTier->value
        ));
    }

    /** Resolves effective architectural tier from argument or active profile. */
    private function resolveTier(?string $tierName): ?AppTier
    {
        if ($tierName !== null && $tierName !== '' && $tierName !== 'all') {
            return AppTier::tryFromProfile($tierName);
        }

        return $this->profile !== null ? AppTier::tryFromProfile($this->profile->name) : null;
    }

    /** Filters OpenAPI spec removing foreign-tier routes and updating metadata for specific tier. */
    private function filterTierSpec(
        string $specJson,
        AppTier $tier,
        ?ServerRequestInterface $request = null
    ): string {
        /** @var array<string, mixed> $spec */
        $spec = JsonArrayHelper::decode($specJson);

        if (isset($spec['info']) && is_array($spec['info'])) {
            $spec['info']['title'] = match ($tier) {
                AppTier::panel()    => 'Ammonly Panel & Platform API v1',
                AppTier::helpdesk() => 'Ammonly Helpdesk API v1',
                AppTier::crm()      => 'Ammonly CRM API v1',
                AppTier::shop()     => 'Ammonly Storefront & E-commerce API v1',
                default             => 'Ammonly ' . $tier->displayName() . ' API v1',
            };
            $spec['info']['description'] = match ($tier) {
                AppTier::panel()    => 'Administrative control plane, identity, access control, '
                    . 'audit and dictionaries.',
                AppTier::helpdesk() => 'Customer ticketing, support service, email communication '
                    . 'and knowledge base.',
                AppTier::crm()      => 'Operational SaaS CRM, quotations, sales pipeline, '
                    . 'inventory and invoicing.',
                AppTier::shop()     => 'Public storefront catalog, shopping cart, checkout '
                    . 'and customer orders.',
                default             => $tier->description(),
            };
        }

        $folder = $tier->folderName();
        $serverUrl = AppUrlResolver::resolveTierUrl($tier, $request, true) ?? "/{$folder}";
        $spec['servers'] = [['url' => $serverUrl, 'description' => ucfirst($folder) . ' Tier Production Server']];
        $compiled = $this->tierCompiler?->loadOrCompile($tier);

        if (isset($spec['paths']) && is_array($spec['paths'])) {
            $filteredPaths = [];
            foreach ($spec['paths'] as $path => $definition) {
                if ($this->isPathAllowedForTier((string) $path, $tier, $compiled)) {
                    $filteredPaths[$path] = $definition;
                }
            }
            $spec['paths'] = $filteredPaths;
        }

        return json_encode($spec, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function isPathAllowedForTier(
        string $path,
        AppTier $tier,
        ?TierCompiledManifest $compiled = null
    ): bool {
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        $engineRegex = '#^/api/v1/(?:(?:' . $tierAlt . ')/)?'
            . '(?:(?:system|user|guest)/)?engine/([a-z0-9_]+)(?:/|$)#';
        if (
            $compiled !== null
            && $compiled->activeModules !== []
            && preg_match($engineRegex, $path, $m) === 1
            && !in_array($m[1], $compiled->activeModules, true)
        ) {
            return false;
        }

        return match ($tier) {
            AppTier::panel()    => !$this->isCrmExclusivePath($path),
            AppTier::helpdesk() => !$this->isAdminOnlyPath($path) && !$this->isCrmCommerceOnlyPath($path),
            AppTier::crm()      => !$this->isAdminOnlyPath($path),
            AppTier::shop()     => str_starts_with($path, '/api/v1/shop'),
            default             => !$this->isAdminOnlyPath($path),
        };
    }

    /** Determines whether an OpenAPI path belongs strictly to administrative operations. */
    private function isAdminOnlyPath(string $path): bool
    {
        $prefixes = [
            '/api/v1/system/context', '/api/v1/instance', '/api/v1/about', '/api/v1/audit', '/api/v1/cron',
            '/api/v1/layout', '/api/v1/settings', '/api/v1/structure', '/api/v1/access', '/api/v1/users/',
            '/api/v1/admin/',
        ];

        return array_any($prefixes, static fn(string $p): bool => str_starts_with($path, $p));
    }

    /** Determines whether an OpenAPI path is exclusive to CRM business operations. */
    private function isCrmCommerceOnlyPath(string $path): bool
    {
        $prefixes = ['/api/v1/tax', '/api/v1/currencies', '/api/v1/inventory', '/api/v1/discounts', '/api/v1/quotes'];

        return array_any($prefixes, static fn(string $p): bool => str_starts_with($path, $p));
    }

    /** Determines whether an OpenAPI path is exclusive to CRM and excluded from Panel. */
    private function isCrmExclusivePath(string $path): bool
    {
        return str_starts_with($path, '/api/v1/quotes/convert-to-order')
            || str_starts_with($path, '/api/v1/inventory/calculate')
            || (bool) preg_match('#^/api/v1/inquiries/[^/]+/convert-to-opportunity$#', $path)
            || (bool) preg_match('#^/api/v1/carts/[^/]+/convert/#', $path);
    }
}
