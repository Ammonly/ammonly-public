<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Forms\CmsForm\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Content\Domain\Model\CmsFormSchemaDefinition;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Content\Pages\Application\Service\CmsPageService;
use App\Core\Content\Pages\Domain\Model\CmsPage;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;
use Twig\Markup;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Lightweight Bridge Page Plugin (`{{ plugin:cms_form slug="..." variant="card|modal" }}` & `#1081 LayoutWidgets`)
 * rendering any published `cms_form` page schema inside template positions or modal dialogs.
 */
final readonly class CmsFormPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['card', 'modal'];

    private TierVisibilityAccessPolicy $accessPolicy;

    public function __construct(
        private ?CmsPageService $pageService = null,
        ?TwigEnvironment $twig = null,
        private ?CmsConfigService $configService = null,
        private ?PowChallengeService $powChallengeService = null,
        ?TranslatorInterface $translator = null,
        ?TierVisibilityAccessPolicy $accessPolicy = null,
        private ?CmsCatalogService $catalogService = null,
        private ?CmsFormSubmissionIntakeService $formIntakeService = null,
    ) {
        parent::__construct($twig, $translator);
        $this->accessPolicy = $accessPolicy ?? new TierVisibilityAccessPolicy();
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $page = $this->resolveTargetPage($options, $locale);
        if ($page === null) {
            return '';
        }

        $schema = CmsFormSchemaDefinition::fromPageNode($page, $page->slug);
        $this->formIntakeService?->recordFormView($schema->formKey, $page->id);

        $variant = $this->resolveVariant($options, 'card');
        $boxId = 'cms-plugin-form-' . $schema->formKey . '-' . $page->id;
        $submitUrl = rtrim($base, '/') . '/forms/' . rawurlencode($page->slug) . '/submit';
        $heading = trim((string) ($options['title'] ?? '')) ?: $page->title;
        $subtitle = trim((string) ($options['subtitle'] ?? '')) ?: ($page->excerpt ?? '');

        $cardCtx = [
            'cms_form_public'  => $schema->toPublicRenderArray($locale),
            'form_submit_url'  => $submitUrl,
            'form_box_id'      => $boxId,
            'privacy_href'     => $this->configService?->privacyUrl($locale) ?? (rtrim($base, '/') . '/privacy-policy'),
            'pow_challenge'    => ($schema->requirePow || $this->powChallengeService !== null)
                ? $this->powChallengeService?->createChallenge()
                : null,
            'current_locale'   => $locale,
            'current_path'     => trim((string) ($options['current_path'] ?? $options['source_url'] ?? '')),
            'inactive_message' => $schema->inactiveMessageForLocale($locale),
            'form_heading'     => $variant === 'modal' ? '' : $heading,
            'form_subtitle'    => $variant === 'modal' ? '' : $subtitle,
        ];

        $cardHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/_partials/cms_form_card.twig', $cardCtx);
        if ($cardHtml === null || $variant !== 'modal') {
            return $cardHtml ?? '';
        }
        $showTrigger = in_array(
            $options['show_trigger'] ?? false,
            [true, 1, '1', 'true', 'yes', 'on'],
            true,
        );

        return $this->renderPluginTemplate(
            'cms_form',
            [
                'variant'       => 'modal',
                'modal_id'      => 'cms-form-modal-' . CmsFormSchemaDefinition::normalizeFormKey($page->slug),
                'slug'          => $page->slug,
                'heading'       => $heading,
                'subtitle'      => $subtitle,
                'close_label'   => CmsBlockSupport::t($this->translator, 'close_btn', 'Close', [], $locale),
                'show_trigger'  => $showTrigger,
                'trigger_label' => trim((string) ($options['trigger_label'] ?? '')) ?: $heading,
                'card_html'     => new Markup($cardHtml, 'UTF-8'),
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /** @param array<string, mixed> $options */
    private function resolveTargetPage(array $options, string $locale): ?CmsPage
    {
        if ($this->pageService === null) {
            return null;
        }
        $pageId = isset($options['page_id']) ? (int) $options['page_id'] : 0;
        $slug = trim((string) ($options['slug'] ?? ($options['page_slug'] ?? ($options['form_key'] ?? ''))));
        $page = null;
        if ($pageId > 0) {
            $page = $this->pageService->getPageById($pageId);
        } elseif ($slug !== '') {
            $page = $this->pageService->getPageBySlug($slug, $locale) ?? $this->pageService->getPageBySlug($slug);
        }
        if ($page === null || !$page->isActive || ((int) ($page->toAccessRow()['special_access'] ?? 1)) !== 1) {
            return null;
        }
        $rawVisitor = $options['visitor_context'] ?? null;
        $visitorCtx = is_array($rawVisitor)
            ? $rawVisitor
            : ['is_authenticated' => !empty($options['customer']), 'identity_space' => 'customer'];

        return $this->pageService->isPageAccessible($page, $this->accessPolicy, $visitorCtx, $this->catalogService)
            ? $page
            : null;
    }
}
