<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Forms\B2bLeadModal\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Storefront Modal B2B Lead & Partner Inquiry Page Plugin (`{{ plugin:b2b_lead_modal }}` & `LayoutWidgets`).
 */
final readonly class B2bLeadModalPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default'];

    public function __construct(
        ?TwigEnvironment $twig = null,
        private ?CmsConfigService $configService = null,
        private ?PowChallengeService $powChallengeService = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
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
        $formKey = self::normalizeFormKey((string) ($options['form_key'] ?? 'partner_application'));
        $leadType = strtolower(trim((string) ($options['lead_type'] ?? 'partner'))) === 'company'
            ? 'company'
            : 'partner';
        $campaign = trim((string) ($options['campaign_public_name'] ?? ''));
        $showMessage = !array_key_exists('show_message', $options) || self::toBool($options['show_message']);
        $showNewsletter = self::toBool($options['show_newsletter'] ?? false) && $campaign !== '';
        $showTrigger = self::toBool($options['show_trigger'] ?? false);
        $modalId = 'shop-lead-modal-' . $formKey;
        $containerId = 'shop-lead-form-box-' . $formKey;
        $actionUrl = SafeCmsUrlFilter::sanitize(
            (string) ($options['action_url'] ?? ($base . '/lead-inquiry/submit')),
            $base . '/lead-inquiry/submit',
        );

        $context = [
            'variant'              => 'default',
            'modal_id'             => $modalId,
            'container_id'         => $containerId,
            'form_key'             => $formKey,
            'lead_type'            => $leadType,
            'campaign_public_name' => $campaign,
            'show_message'         => $showMessage,
            'show_newsletter'      => $showNewsletter,
            'show_trigger'         => $showTrigger,
            'action_url'           => $actionUrl,
            'csrf_token'           => trim((string) ($options['csrf_token'] ?? '')),
            'title'                => $this->resolveText(
                $options,
                'title',
                'b2b_lead_modal_title',
                'B2B & Partner Inquiry',
                $locale,
            ),
            'subtitle'             => $this->resolveText(
                $options,
                'subtitle',
                'b2b_lead_modal_subtitle',
                'Leave your company contact details and our team will get back to you shortly.',
                $locale,
            ),
            'button_label'         => $this->resolveText(
                $options,
                'button_label',
                'b2b_lead_submit_btn',
                'Send Inquiry',
                $locale,
            ),
            'trigger_label'        => $this->resolveText(
                $options,
                'trigger_label',
                'b2b_lead_trigger_btn',
                'Become a Partner',
                $locale,
            ),
            'labels'               => [
                'company'    => CmsBlockSupport::t(
                    $this->translator,
                    'b2b_lead_company_label',
                    'Company Name',
                    [],
                    $locale,
                ),
                'full_name'  => CmsBlockSupport::t(
                    $this->translator,
                    'b2b_lead_full_name_label',
                    'Full Name',
                    [],
                    $locale,
                ),
                'phone'      => CmsBlockSupport::t($this->translator, 'b2b_lead_phone_label', 'Phone', [], $locale),
                'email'      => CmsBlockSupport::t($this->translator, 'b2b_lead_email_label', 'Email', [], $locale),
                'message'    => CmsBlockSupport::t(
                    $this->translator,
                    'b2b_lead_message_label',
                    'Short Notes',
                    [],
                    $locale,
                ),
                'privacy'    => CmsBlockSupport::t(
                    $this->translator,
                    'b2b_lead_privacy_consent',
                    'I acknowledge the Privacy Policy and consent to contact regarding this inquiry.',
                    [],
                    $locale,
                ),
                'newsletter' => CmsBlockSupport::t(
                    $this->translator,
                    'b2b_lead_newsletter_consent',
                    'Also send me product briefings and partner updates (optional).',
                    [],
                    $locale,
                ),
            ],
            'shop_base'            => $base,
            'current_locale'       => $locale,
            'source_url'           => trim((string) ($options['current_path'] ?? $options['source_url'] ?? '')),
            'privacy_href'         => $this->configService?->privacyUrl($locale) ?? ($base . '/privacy-policy'),
            'pow_challenge'        => $this->powChallengeService?->createChallenge(),
        ];

        return $this->renderPluginTemplate(
            'b2b_lead_modal',
            $context,
            'cms/plugins/_b2b_lead_modal.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    private static function normalizeFormKey(string $raw): string
    {
        $clean = preg_replace('/[^a-z0-9_-]/', '_', strtolower(trim($raw))) ?? '';
        $trimmed = trim($clean, '_-');

        return $trimmed !== '' ? substr($trimmed, 0, 64) : 'partner_application';
    }

    private static function toBool(mixed $value): bool
    {
        return \App\Shared\Utils\ScalarNormalizer::toBool($value);
    }

    /** @param array<string, mixed> $options */
    private function resolveText(
        array $options,
        string $optionKey,
        string $transKey,
        string $fallback,
        string $locale,
    ): string {
        $raw = trim((string) ($options[$optionKey] ?? ''));

        return $raw !== '' ? $raw : CmsBlockSupport::t($this->translator, $transKey, $fallback, [], $locale);
    }
}
