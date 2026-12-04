<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Template\Application\Service\StorefrontColorTokenResolver;
use App\Core\Template\Application\Service\StorefrontPreviewTokenService;
use App\Core\Template\Application\Service\StorefrontStyleTokenCompiler;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves CSP-safe external stylesheet `/shop/assets/theme-tokens/{id}.css` eliminating client-side FOUC
 * for customized `color_primary` and `color_accent` tokens in `#1080` (`view_templates`).
 *
 * @package App\Modules\Shop\Presentation\Web
 */
final readonly class StorefrontThemeAssetController
{
    private const string UNSAFE_CSS_RX = '/(?:@import\s+(?:url\s*\(\s*)?[\'"]?(?:https?:|\/\/|data:)|'
        . 'url\s*\(\s*[\'"]?\s*(?:https?:|\/\/|javascript:|vbscript:|data\s*:\s*text\/html)|'
        . 'expression\s*\(|-moz-binding\s*:|behavior\s*:)/i';

    private const string IMMUTABLE_CACHE = 'public, max-age=31536000, immutable';
    private const string DEFAULT_CACHE = 'public, max-age=3600, stale-while-revalidate=86400';

    private StorefrontPreviewTokenService $previewTokenService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?ViewTemplateResolverService $templateResolver = null,
        ?StorefrontPreviewTokenService $previewTokenService = null,
        private ?string $publicCacheDir = null,
    ) {
        $this->previewTokenService = $previewTokenService ?? new StorefrontPreviewTokenService();
    }

    public function themeTokensCss(
        ServerRequestInterface $request,
        int $themeId,
        ?string $versionSlug = null,
    ): ResponseInterface {
        $query = $request->getQueryParams();
        $hasValidToken = $this->isPreviewTokenAuthorized($query, $themeId);
        $resolved = $this->templateResolver !== null && $themeId > 0
            ? $this->templateResolver->resolveStorefrontTheme($themeId, null, $hasValidToken)
            : ['template_id' => null, 'style_config' => []];
        $styleConfig = is_array($resolved['style_config'] ?? null) ? $resolved['style_config'] : [];

        $hasPreviewQuery = $this->hasAnyPreviewQuery($query);
        if ($hasPreviewQuery && $hasValidToken) {
            $styleConfig = $this->mergeQueryStyleOverrides($styleConfig, $query);
        }

        $css = StorefrontColorTokenResolver::buildThemeTokensCss($themeId, $styleConfig)
            . $this->loadSafeCustomThemeCss($resolved, $styleConfig);
        $isPrivate = $hasValidToken || $hasPreviewQuery;
        $isPinned = !$isPrivate && $this->hasPinnedVersion($query, $versionSlug);
        if ($isPinned) {
            $this->persistStaticTokenFile($versionSlug, $css);
        }
        $publicCache = $isPinned ? self::IMMUTABLE_CACHE : self::DEFAULT_CACHE;
        $cacheControl = $isPrivate ? 'private, no-store' : $publicCache;

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/css; charset=UTF-8')
            ->withHeader('Cache-Control', $cacheControl)
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $response->getBody()->write($css);

        return $response;
    }

    /** @param array<string, mixed> $query */
    private function hasPinnedVersion(array $query, ?string $versionSlug): bool
    {
        if ($versionSlug !== null && $versionSlug !== '') {
            return true;
        }
        $ver = is_string($query['v'] ?? null) ? trim($query['v']) : '';

        return $ver !== '' && $ver !== '1';
    }

    private function persistStaticTokenFile(?string $versionSlug, string $css): void
    {
        if (
            $this->publicCacheDir === null
            || $versionSlug === null
            || preg_match('/^[a-z]+-\d+-[a-f0-9]{6,32}$/', $versionSlug) !== 1
        ) {
            return;
        }
        $dir = rtrim($this->publicCacheDir, '/\\');
        if (!SafeDirectory::ensureIfWritable($dir, 0755)) {
            return;
        }
        $target = SafeStoragePathResolver::resolveWritable($dir, $versionSlug . '.css');
        if ($target !== null) {
            SafeDirectory::writeFileAtomically($target, $css, 0644, 0755);
        }
    }

    /**
     * @param array<string, mixed> $resolved
     * @param array<string, mixed> $styleConfig
     */
    private function loadSafeCustomThemeCss(array $resolved, array $styleConfig): string
    {
        $packageCode = is_string($resolved['package_code'] ?? null) ? $resolved['package_code'] : null;
        $preset = is_string($styleConfig['preset'] ?? null) ? $styleConfig['preset'] : null;
        $cssPath = $this->templateResolver?->getPackageResolver()->resolveCustomStylesheetPath($packageCode, $preset);
        if ($cssPath === null) {
            return '';
        }

        $rawCss = @file_get_contents($cssPath);
        $isSafe = $rawCss !== false && trim($rawCss) !== '' && preg_match(self::UNSAFE_CSS_RX, $rawCss) !== 1;

        return $isSafe ? "\n" . $rawCss : '';
    }

    /** @param array<string, mixed> $query */
    private function isPreviewTokenAuthorized(array $query, int $themeId): bool
    {
        $rawToken = is_string($query['pv_token'] ?? null) ? $query['pv_token'] : null;
        $themeCode = is_string($query['shop_theme'] ?? null) ? trim($query['shop_theme']) : '';

        return $this->previewTokenService->verify($rawToken, $themeId, $themeCode)
            || $this->previewTokenService->verify($rawToken, $themeId, '');
    }

    /** @param array<string, mixed> $query */
    private function hasAnyPreviewQuery(array $query): bool
    {
        if (isset($query['pv_token'])) {
            return true;
        }
        foreach (array_keys(StorefrontStyleTokenCompiler::PREVIEW_QUERY_MAP) as $qKey) {
            if (isset($query[$qKey])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $styleConfig
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function mergeQueryStyleOverrides(array $styleConfig, array $query): array
    {
        foreach (StorefrontStyleTokenCompiler::PREVIEW_QUERY_MAP as $q => $k) {
            if (is_string($query[$q] ?? null)) {
                $styleConfig[$k] = $query[$q];
            }
        }

        return StorefrontStyleTokenCompiler::sanitizeStyleConfig($styleConfig);
    }
}
