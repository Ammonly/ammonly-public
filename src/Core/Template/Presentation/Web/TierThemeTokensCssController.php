<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\StorefrontColorTokenResolver;
use App\Core\Template\Application\Service\StorefrontPreviewTokenService;
use App\Core\Template\Application\Service\TierShellTemplateResolver;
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
    private StorefrontPreviewTokenService $previewTokenService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?TierShellTemplateResolver $shellResolver = null,
        ?StorefrontPreviewTokenService $previewTokenService = null,
    ) {
        $this->previewTokenService = $previewTokenService ?? new StorefrontPreviewTokenService();
    }

    public function themeTokensCss(ServerRequestInterface $request, int $templateId): ResponseInterface
    {
        $query = $request->getQueryParams();
        $rawToken = is_string($query['pv_token'] ?? null) ? $query['pv_token'] : null;
        $hasValidPreview = $this->previewTokenService->verify($rawToken, $templateId, '');

        $styleConfig = $this->shellResolver !== null
            ? $this->shellResolver->resolveShellStyleForTokens($templateId, $hasValidPreview)
            : [];
        $css = StorefrontColorTokenResolver::buildTierShellTokensCss($templateId, $styleConfig);
        $cacheControl = $hasValidPreview
            ? 'private, no-store'
            : 'public, max-age=3600, stale-while-revalidate=86400';

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/css; charset=UTF-8')
            ->withHeader('Cache-Control', $cacheControl)
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $response->getBody()->write($css);

        return $response;
    }
}
