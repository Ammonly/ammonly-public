<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Registry\FieldMechanismRegistryFactory;
use App\Core\Engine\Application\Service\DeclarativeFieldPayloadNormalizer;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Template\Application\Service\StorefrontPackageTemplateResolver;
use App\Core\Template\Application\Service\StorefrontPreviewTokenService;
use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use App\Core\Tier\Domain\Model\AppTier;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Twig extension registering `safe_storefront_url`, `shop_theme_template`, and `storefront_preview_token`
 * without eagerly initializing Twig's `ExtensionSet` before storefront globals are seeded.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final class SafeStorefrontUrlTwigExtension extends AbstractAttributeTwigExtension
{
    private StorefrontPackageTemplateResolver $packageResolver;
    private StorefrontPreviewTokenService $previewTokenService;
    private ?PowChallengeService $powChallengeService;

    public function __construct(
        ?StorefrontPackageTemplateResolver $packageResolver = null,
        ?StorefrontPreviewTokenService $previewTokenService = null,
        ?PowChallengeService $powChallengeService = null
    ) {
        $this->packageResolver = $packageResolver ?? new StorefrontPackageTemplateResolver();
        $this->previewTokenService = $previewTokenService ?? new StorefrontPreviewTokenService();
        $this->powChallengeService = $powChallengeService;
    }

    public function setPowChallengeService(?PowChallengeService $powChallengeService): void
    {
        $this->powChallengeService = $powChallengeService;
    }

    /** @return array<string, mixed>|null */
    #[AsTwigFunction('shop_pow_challenge')]
    public function createPowChallenge(): ?array
    {
        return $this->powChallengeService?->createChallenge();
    }

    #[AsTwigFilter('safe_storefront_url')]
    public static function sanitizeUrl(mixed $url, string $fallback = '#'): string
    {
        return SafeStorefrontUrlFilter::sanitize($url, $fallback);
    }

    /**
     * @param array<string, mixed> $fieldSpec
     * @return array<string, mixed>
     */
    #[AsTwigFunction('plugin_field_mechanism_spec')]
    public static function resolvePluginFieldMechanismSpec(array $fieldSpec, ?string $moduleName = null): array
    {
        $registry = FieldMechanismRegistryFactory::fromBasePath(dirname(__DIR__, 5));
        $normalizer = new DeclarativeFieldPayloadNormalizer(null, AppTier::shop()->prefix(), $registry);

        return $normalizer->buildPublicPluginMechanismSpec($fieldSpec, $moduleName);
    }

    /** @param array<string, mixed> $context */
    #[AsTwigFunction('storefront_preview_token', needsContext: true)]
    public function issuePreviewToken(
        array $context,
        int $templateId = 0,
        string $code = '',
        string $purpose = StorefrontPreviewTokenService::DEFAULT_PURPOSE,
    ): string {
        $currentUser = is_array($context['current_user'] ?? null) ? $context['current_user'] : [];
        $actorId = (int) ($currentUser['id'] ?? $context['current_user_id'] ?? 0);
        if ($templateId <= 0 || $actorId <= 0 || $code === '*') {
            return '';
        }
        $ttl = RuntimeSettingResolver::getInt('storefront.preview_token_ttl_seconds');

        return $this->previewTokenService->sign($templateId, $code, $ttl, null, $actorId, $purpose);
    }

    /**
     * Resolves a storefront template/partial against the active physical package (`shop/themes/{slug}/...`),
     * falling back cleanly to `shop/...`.
     *
     * @param array<string, mixed> $context
     */
    #[AsTwigFunction('shop_theme_template', needsContext: true)]
    public function resolveThemeTemplate(array $context, string $logicalTwigPath): string
    {
        $uiTheme = strtolower(trim((string) ($context['ui_theme'] ?? $context['shop_ui_theme'] ?? '')));
        if ($uiTheme === 'wcag') {
            return $this->packageResolver->resolve($logicalTwigPath, 'template_storefront_wcag', 'wcag-aaa');
        }

        $activeTheme = is_array($context['active_storefront_theme'] ?? null)
            ? $context['active_storefront_theme']
            : [];
        $baseStyle = is_array($context['storefront_base_style'] ?? null)
            ? $context['storefront_base_style']
            : [];
        $packageCode = is_string($activeTheme['package_code'] ?? null) ? $activeTheme['package_code'] : null;
        $parentPkg = is_string($baseStyle['parent_package_code'] ?? null) ? $baseStyle['parent_package_code'] : null;
        $preset = null;
        if (is_string($baseStyle['preset'] ?? null)) {
            $preset = $baseStyle['preset'];
        } elseif (is_string($context['shop_preset'] ?? null)) {
            $preset = $context['shop_preset'];
        }

        return $this->packageResolver->resolve($logicalTwigPath, $packageCode, $preset, $parentPkg);
    }
}
