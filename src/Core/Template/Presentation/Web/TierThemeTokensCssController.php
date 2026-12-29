<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Template\Application\Service\CmsColorTokenResolver;
use App\Core\Template\Application\Service\CmsPreviewTokenService;
use App\Core\Template\Application\Service\ThemeTokensStaticFilePersister;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Service\MaintenanceModeLockService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves CSP-safe external stylesheet `/assets/theme-tokens/{id}.css` across all 4 tiers
 * (`panel`, `helpdesk`, `crm`, `shop`) for shell template color/layout customizations in `#1080`.
 *
 * @package App\Core\Template\Presentation\Web
 */
final readonly class TierThemeTokensCssController
{
    private const string IMMUTABLE_CACHE = 'public, max-age=31536000, immutable';
    private const string DEFAULT_CACHE = 'public, max-age=3600, stale-while-revalidate=86400';
    private const string NO_STORE_CACHE = 'private, no-store';
    private const string TOKEN_ROUTE_REGEX
        = '#^/assets/theme-tokens/((?:([a-z][a-z0-9_]{0,14})-)?(\d+)(?:-([a-f0-9]{6,32}))?)\.css$#';

    private CmsPreviewTokenService $previewTokenService;

    /**
     * Lightweight front-controller fast-path serving `/assets/theme-tokens/*.css` without booting the full container.
     */
    public static function tryServeFastPath(
        string $rootDir,
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        ?TierShellTemplateResolver $shellResolver = null,
    ): ?ResponseInterface {
        $tier = self::resolveRequestTierStatic($request);
        if ($request->getMethod() !== 'GET'
            || $tier->descriptor()->exposesGuestPlane()
            || preg_match(self::TOKEN_ROUTE_REGEX, $request->getUri()->getPath(), $m) !== 1
            || (new MaintenanceModeLockService($rootDir))->isActive()
        ) {
            return null;
        }
        try {
            $resolver = $shellResolver ?? TierShellTemplateResolver::fromEnvironment($tier);
            $cacheDir = rtrim($rootDir, '/\\') . '/public/assets/theme-tokens';

            return (new self($responseFactory, $resolver, null, $cacheDir))
                ->themeTokensCss($request, (int) $m[3], ($m[4] ?? '') !== '' ? $m[1] : null);
        } catch (Exception $e) {
            error_log('[TierThemeTokensCssController::tryServeFastPath] ' . $e->getMessage());

            return null;
        }
    }

    private static function resolveRequestTierStatic(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier || (is_string($attr) && $attr !== '')) {
            return ActiveTierRequestResolver::resolve($request);
        }

        return (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());
    }

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?TierShellTemplateResolver $shellResolver = null,
        ?CmsPreviewTokenService $previewTokenService = null,
        private ?string $publicCacheDir = null,
    ) {
        $this->previewTokenService = $previewTokenService ?? new CmsPreviewTokenService();
    }

    public function themeTokensCss(
        ServerRequestInterface $request,
        int $templateId,
        ?string $versionSlug = null,
    ): ResponseInterface {
        $query = $request->getQueryParams();
        $rawToken = is_string($query['pv_token'] ?? null) ? $query['pv_token'] : null;
        $hasValidPreview = $this->previewTokenService->verify($rawToken, $templateId, '');

        $styleConfig = $this->shellResolver !== null
            ? $this->shellResolver->resolveShellStyleForTokens($templateId, $hasValidPreview)
            : [];
        $expectedHash = $this->shellResolver !== null
            ? $this->shellResolver->resolveShellVersionHash($templateId, $hasValidPreview)
            : '';
        $tier = $this->shellResolver?->getTier() ?? $this->resolveFallbackTier($request);
        $tierSeg = rtrim($tier->prefix(), '_') ?: ('t' . $tier->tierId());
        $mismatched = !$hasValidPreview && ThemeTokensStaticFilePersister::isMismatchedVersionSlug(
            $versionSlug, $tierSeg, $templateId, $expectedHash
        );
        if ($mismatched) {
            return $this->buildCanonicalRedirectOrNotFound($request, $tierSeg, $templateId, $expectedHash);
        }

        $css = CmsColorTokenResolver::buildTierShellTokensCss($templateId, $styleConfig);
        $isPinnedVersion = !$hasValidPreview && ThemeTokensStaticFilePersister::hasMatchingPinnedVersion(
            $query, $versionSlug, $tierSeg, $templateId, $expectedHash
        );
        if ($isPinnedVersion) {
            ThemeTokensStaticFilePersister::persistAndPrune(
                $this->publicCacheDir, $versionSlug, $tierSeg, $templateId, $expectedHash, $css
            );
        }
        $publicCache = $isPinnedVersion ? self::IMMUTABLE_CACHE : self::DEFAULT_CACHE;
        $cacheControl = $hasValidPreview ? self::NO_STORE_CACHE : $publicCache;

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/css; charset=UTF-8')
            ->withHeader('Cache-Control', $cacheControl)
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $response->getBody()->write($css);

        return $response;
    }

    private function buildCanonicalRedirectOrNotFound(
        ServerRequestInterface $request,
        string $tierSeg,
        int $templateId,
        string $expectedHash,
    ): ResponseInterface {
        $canonical = ThemeTokensStaticFilePersister::computeCanonicalSlug($tierSeg, $templateId, $expectedHash);
        if ($canonical === null) {
            return $this->responseFactory->createResponse(404)
                ->withHeader('Cache-Control', self::NO_STORE_CACHE)
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }
        $dir = rtrim(str_replace('\\', '/', dirname($request->getUri()->getPath())), '/');
        $canonicalPath = ($dir !== '' && $dir !== '.' ? $dir : '/assets/theme-tokens') . '/' . $canonical . '.css';

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', $canonicalPath)
            ->withHeader('Cache-Control', self::NO_STORE_CACHE)
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function resolveFallbackTier(ServerRequestInterface $request): AppTier
    {
        return self::resolveRequestTierStatic($request);
    }
}
