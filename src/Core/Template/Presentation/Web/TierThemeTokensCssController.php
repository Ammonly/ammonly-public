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
    private const string NO_STORE_CACHE = 'private, no-store';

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
        $expectedHash = $this->shellResolver !== null
            ? $this->shellResolver->resolveShellVersionHash($templateId, $hasValidPreview)
            : '';
        if (!$hasValidPreview && $this->isMismatchedVersionSlug($versionSlug, $expectedHash)) {
            return $this->buildCanonicalRedirectOrNotFound($request, $templateId, $versionSlug, $expectedHash);
        }

        $css = StorefrontColorTokenResolver::buildTierShellTokensCss($templateId, $styleConfig);
        $isPinnedVersion = !$hasValidPreview && $this->hasMatchingPinnedVersion($query, $versionSlug, $expectedHash);
        if ($isPinnedVersion) {
            $this->persistStaticTokenFile($versionSlug, $css);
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

    private function isMismatchedVersionSlug(?string $versionSlug, string $expectedHash): bool
    {
        if ($versionSlug === null || $versionSlug === '' || $expectedHash === '') {
            return false;
        }
        if ($expectedHash === '__missing__') {
            return true;
        }
        $pos = strrpos($versionSlug, '-');
        $requestedHash = $pos !== false ? substr($versionSlug, $pos + 1) : '';

        return $requestedHash === '' || !hash_equals($expectedHash, $requestedHash);
    }

    private function buildCanonicalRedirectOrNotFound(
        ServerRequestInterface $request,
        int $templateId,
        ?string $versionSlug,
        string $expectedHash,
    ): ResponseInterface {
        if ($expectedHash === '__missing__') {
            return $this->responseFactory->createResponse(404)
                ->withHeader('Cache-Control', self::NO_STORE_CACHE)
                ->withHeader('X-Content-Type-Options', 'nosniff');
        }
        $tierSeg = ($versionSlug !== null && preg_match('/^([a-z]+)-\d+-/', $versionSlug, $m) === 1) ? $m[1] : 'p';
        $dir = rtrim(str_replace('\\', '/', dirname($request->getUri()->getPath())), '/');
        $canonicalPath = ($dir !== '' && $dir !== '.' ? $dir : '/assets/theme-tokens')
            . '/' . $tierSeg . '-' . $templateId . '-' . $expectedHash . '.css';

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', $canonicalPath)
            ->withHeader('Cache-Control', self::NO_STORE_CACHE)
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /** @param array<string, mixed> $query */
    private function hasMatchingPinnedVersion(array $query, ?string $versionSlug, string $expectedHash): bool
    {
        if ($versionSlug !== null && $versionSlug !== '') {
            return $expectedHash !== '__missing__';
        }
        $ver = is_string($query['v'] ?? null) ? trim($query['v']) : '';
        if ($ver === '' || $ver === '1' || $expectedHash === '__missing__') {
            return false;
        }

        return $expectedHash === '' || hash_equals($expectedHash, $ver);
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
