<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Template\Application\Service\StorefrontColorTokenResolver;
use App\Core\Template\Application\Service\StorefrontPreviewTokenService;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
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

    private StorefrontPreviewTokenService $previewTokenService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?TierShellTemplateResolver $shellResolver = null,
        ?StorefrontPreviewTokenService $previewTokenService = null,
        private ?string $publicCacheDir = null,
    ) {
        $this->previewTokenService = $previewTokenService ?? new StorefrontPreviewTokenService();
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
        $css = StorefrontColorTokenResolver::buildTierShellTokensCss($templateId, $styleConfig);
        $isPinnedVersion = !$hasValidPreview && $this->hasPinnedVersion($query, $versionSlug);
        if ($isPinnedVersion) {
            $this->persistStaticTokenFile($versionSlug, $css);
        }
        $publicCache = $isPinnedVersion ? self::IMMUTABLE_CACHE : self::DEFAULT_CACHE;
        $cacheControl = $hasValidPreview ? 'private, no-store' : $publicCache;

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
}
