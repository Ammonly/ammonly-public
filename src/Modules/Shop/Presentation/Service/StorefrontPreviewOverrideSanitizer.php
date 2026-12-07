<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\StorefrontColorTokenResolver;
use App\Core\Template\Application\Service\StorefrontPreviewTokenService;
use App\Core\Template\Application\Service\StorefrontStyleTokenCompiler;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Validates HMAC-signed `pv_token` preview parameters and sanitizes live Theme Studio Customizer
 * query overrides without style injection.
 *
 * @package App\Modules\Shop\Presentation\Service
 */
final readonly class StorefrontPreviewOverrideSanitizer
{
    private const array ALLOWED_FONTS = ['sans', 'serif', 'display', 'system', 'mono'];
    private const array ALLOWED_HEADERS = [
        'standard', 'sticky', 'editorial_split', 'floating_pill', 'minimal_checkout',
    ];
    private const array ALLOWED_HEROES = [
        'clean_commerce', 'orbital_3d', 'editorial_lookbook', 'bento_mosaic', 'wcag_clean',
    ];
    private const array ALLOWED_CARDS = [
        'clean_commerce', 'glass_tech', 'minimal_gallery', 'bento_tile', 'wcag_accessible', 'default',
    ];
    private const array ALLOWED_FOOTERS = [
        'columns_card', 'editorial_minimal', 'bento_grid', 'wcag_structured', 'default',
    ];
    private const array ALLOWED_CONTAINERS = ['standard', 'wide', 'full', 'container-xl', 'container-lg'];
    private const array ALLOWED_RADII = ['sharp', 'soft', 'rounded', 'pill'];
    private const array ALLOWED_DENSITIES = ['compact', 'comfortable', 'spacious'];

    private const array PREVIEW_COLOR_MAP = [
        'preview_primary'      => 'color_primary',
        'preview_accent'       => 'color_accent',
        'preview_primary_dark' => 'color_primary_dark',
        'preview_canvas'       => 'color_canvas',
        'preview_surface'      => 'color_surface',
    ];

    private StorefrontPreviewTokenService $tokenService;

    public function __construct(?StorefrontPreviewTokenService $tokenService = null)
    {
        $this->tokenService = $tokenService ?? new StorefrontPreviewTokenService();
    }

    /**
     * Extracts preview target (`id`, `code`, `is_preview`, `allow_draft`, `pv_token`) from request query.
     *
     * @return array{
     *     preview_id: int|null, preview_code: string|null, is_preview: bool,
     *     allow_draft: bool, pv_token: string|null
     * }
     */
    public function extractPreviewTarget(ServerRequestInterface $request, ?int $menuThemeId = null): array
    {
        $q = $request->getQueryParams();
        $rawId = $q['template_style'] ?? null;
        $previewId = (is_scalar($rawId) && (int) $rawId > 0) ? (int) $rawId : null;
        $rawCode = $q['shop_theme'] ?? null;
        $previewCode = (is_string($rawCode) && trim($rawCode) !== '') ? trim($rawCode) : null;
        $rawToken = is_string($q['pv_token'] ?? null) && trim($q['pv_token']) !== '' ? trim($q['pv_token']) : null;

        $isQueryPreview = $previewId !== null || $previewCode !== null;
        $allowDraft = $rawToken !== null
            && $this->tokenService->verify($rawToken, $previewId ?? 0, $previewCode ?? '');
        $effectiveId = $isQueryPreview ? $previewId : $menuThemeId;

        return [
            'preview_id'   => $effectiveId,
            'preview_code' => $previewCode,
            'is_preview'   => $isQueryPreview && $allowDraft,
            'allow_draft'  => $allowDraft,
            'pv_token'     => $allowDraft ? $rawToken : null,
        ];
    }

    /**
     * Applies HMAC-authorized live Theme Studio Customizer query overrides onto `$styleConfig`.
     *
     * @param array<string, mixed> $styleConfig
     * @return array<string, mixed>
     */
    public function applyAuthorizedLiveOverrides(
        ServerRequestInterface $request,
        array $styleConfig,
        bool $hasValidToken
    ): array {
        if (!$hasValidToken) {
            return $styleConfig;
        }
        $q = $request->getQueryParams();
        foreach (self::PREVIEW_COLOR_MAP as $qKey => $cfgKey) {
            $norm = StorefrontColorTokenResolver::normalizeHexColor($q[$qKey] ?? null);
            if ($norm !== null) {
                $styleConfig[$cfgKey] = $norm;
            }
        }
        $enumMap = [
            'preview_font'         => ['font_family', self::ALLOWED_FONTS],
            'preview_font_heading' => ['font_heading', self::ALLOWED_FONTS],
            'preview_font_body'    => ['font_body', self::ALLOWED_FONTS],
            'preview_header'       => ['header_variant', self::ALLOWED_HEADERS],
            'preview_hero'         => ['hero_variant', self::ALLOWED_HEROES],
            'preview_cards'        => ['card_variant', self::ALLOWED_CARDS],
            'preview_footer'       => ['footer_variant', self::ALLOWED_FOOTERS],
            'preview_container'    => ['container_size', self::ALLOWED_CONTAINERS],
            'preview_radius'       => ['radius_scale', self::ALLOWED_RADII],
            'preview_density'      => ['density', self::ALLOWED_DENSITIES],
            'preview_btn_style'    => ['button_style', StorefrontStyleTokenCompiler::BUTTON_STYLES],
            'preview_chrome'       => ['default_chrome', StorefrontStyleTokenCompiler::DEFAULT_CHROME_OPTIONS],
        ];
        foreach ($enumMap as $qKey => [$cfgKey, $allowed]) {
            $val = is_string($q[$qKey] ?? null) ? strtolower(trim($q[$qKey])) : '';
            if ($val !== '' && in_array($val, $allowed, true)) {
                $styleConfig[$cfgKey] = $val;
            }
        }
        foreach (['preview_topbar' => 'show_topbar', 'preview_show_footer' => 'show_footer'] as $qKey => $cfgKey) {
            if (is_scalar($q[$qKey] ?? null) && in_array((string) $q[$qKey], ['0', '1', 'true', 'false'], true)) {
                $styleConfig[$cfgKey] = in_array((string) $q[$qKey], ['1', 'true'], true);
            }
        }

        return $styleConfig;
    }

    /**
     * Builds query string for `/shop/assets/theme-tokens/{id}.css` preserving live Customizer overrides.
     */
    public function buildTokensCssQuery(
        ServerRequestInterface $request,
        string $versionHash,
        string $preset,
        bool $hasValidToken,
        ?string $pvToken = null,
        string $themeCode = ''
    ): string {
        $params = ['v' => $versionHash !== '' ? $versionHash : '1'];
        if (!$hasValidToken) {
            return http_build_query($params);
        }

        $q = $request->getQueryParams();
        $forwarded = $this->collectSignedTokenPreviewParams($q);
        if ($forwarded !== [] || $pvToken !== null) {
            $params['preset'] = $preset;
            if ($themeCode !== '') {
                $params['shop_theme'] = $themeCode;
            }
            $params = array_merge($params, $forwarded);
            if ($pvToken !== null) {
                $params['pv_token'] = $pvToken;
            }
        }

        return http_build_query($params);
    }

    /**
     * @param array<string, mixed> $q
     * @return array<string, string>
     */
    private function collectSignedTokenPreviewParams(array $q): array
    {
        $out = [];
        foreach (array_keys(self::PREVIEW_COLOR_MAP) as $qKey) {
            $norm = StorefrontColorTokenResolver::normalizeHexColor($q[$qKey] ?? null);
            if ($norm !== null) {
                $out[$qKey] = $norm;
            }
        }
        $enumForward = [
            'preview_font_heading' => self::ALLOWED_FONTS,
            'preview_font_body'    => self::ALLOWED_FONTS,
            'preview_radius'       => self::ALLOWED_RADII,
            'preview_density'      => self::ALLOWED_DENSITIES,
            'preview_btn_style'    => StorefrontStyleTokenCompiler::BUTTON_STYLES,
            'preview_container'    => self::ALLOWED_CONTAINERS,
        ];
        foreach ($enumForward as $qKey => $allowed) {
            $val = is_string($q[$qKey] ?? null) ? strtolower(trim($q[$qKey])) : '';
            if ($val !== '' && in_array($val, $allowed, true)) {
                $out[$qKey] = $val;
            }
        }

        return $out;
    }
}
