<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Domain\Model\CmsFormSchemaDefinition;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Lightweight Bridge Plugin Block (`{{ plugin:cms_form slug="..." variant="card|modal" }}` & `#1081 LayoutWidgets`)
 * rendering any published `cms_form` page schema inside template positions or modal dialogs without duplicating
 * form definitions.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class CmsFormPluginBlock implements BlockInterface
{
    private StorefrontViewAccessPolicy $accessPolicy;

    public function __construct(
        private ShopPageService $pageService,
        private ?TwigEnvironment $twig = null,
        private ?StorefrontConfigService $configService = null,
        private ?PowChallengeService $powChallengeService = null,
        private ?TranslatorInterface $translator = null,
        ?StorefrontViewAccessPolicy $accessPolicy = null,
        private ?ShopCatalogService $catalogService = null,
        private ?CmsFormSubmissionIntakeService $formIntakeService = null,
    ) {
        $this->accessPolicy = $accessPolicy ?? new StorefrontViewAccessPolicy();
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $locale = ShopBlockSupport::locale($options);
        $base = ShopBlockSupport::shopBase($options);
        $page = $this->resolveTargetPage($options, $locale);
        if ($page === null) {
            return '';
        }

        $schema = CmsFormSchemaDefinition::fromPageNode($page, $page->slug);
        $this->formIntakeService?->recordFormView($schema->formKey, $page->id);

        $variant = strtolower(trim((string) ($options['variant'] ?? 'card')));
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

        $cardHtml = ShopBlockSupport::renderTwig($this->twig, 'cms/_partials/cms_form_card.twig', $cardCtx);
        if ($cardHtml === null) {
            return '';
        }

        return $variant === 'modal'
            ? $this->wrapInModal($page->slug, $heading, $subtitle, $cardHtml, $options, $locale)
            : $cardHtml;
    }

    /** @param array<string, mixed> $options */
    private function resolveTargetPage(array $options, string $locale): ?ShopPage
    {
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

    /** @param array<string, mixed> $options */
    private function wrapInModal(
        string $slug,
        string $heading,
        string $subtitle,
        string $cardHtml,
        array $options,
        string $locale,
    ): string {
        $e = ShopBlockSupport::esc(...);
        $modalId = 'cms-form-modal-' . CmsFormSchemaDefinition::normalizeFormKey($slug);
        $closeLabel = $e(ShopBlockSupport::t($this->translator, 'close_btn', 'Close', [], $locale));
        $showTrigger = in_array($options['show_trigger'] ?? false, [true, 1, '1', 'true', 'yes', 'on'], true);
        $triggerLbl = trim((string) ($options['trigger_label'] ?? '')) ?: $heading;
        $triggerHtml = $showTrigger
            ? '<button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#'
                . $e($modalId) . '">' . $e($triggerLbl) . '</button>'
            : '';
        $subHtml = $subtitle !== ''
            ? '<p class="extra-small text-body-secondary mb-0">' . $e($subtitle) . '</p>'
            : '';

        return $triggerHtml
            . '<div class="modal fade" id="' . $e($modalId) . '" data-cms-form-modal="' . $e($slug)
            . '" tabindex="-1" aria-labelledby="' . $e($modalId) . '-title" aria-hidden="true">'
            . '<div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">'
            . '<div class="modal-header">'
            . '<div><h3 class="modal-title h5 fw-bold mb-1" id="' . $e($modalId) . '-title">'
            . $e($heading) . '</h3>' . $subHtml . '</div>'
            . '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="'
            . $closeLabel . '"></button></div>'
            . '<div class="modal-body p-0">' . $cardHtml . '</div>'
            . '</div></div></div>';
    }
}
