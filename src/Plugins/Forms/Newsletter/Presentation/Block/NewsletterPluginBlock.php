<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Forms\Newsletter\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Content\Forms\Domain\Service\CampaignPublicNameListParser;
use App\Core\Content\Forms\Domain\Service\NewsletterPluginConsentSpecParser;
use App\Core\Content\Forms\Domain\Service\NewsletterPluginFieldSpecParser;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Newsletter, Announcement Bar & Support Hotline Page Plugin (`{{ plugin:newsletter }}` & `LayoutWidgets`).
 *
 * Supports configurable `campaign_names` and `form_fields`. Always keeps GDPR consent checkboxes UNCHECKED.
 */
final readonly class NewsletterPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = [
        'default',
        'compact',
        'footer_form',
        'inline',
        'announcement_bar',
        'support_hotline',
    ];
    private const string VIEWS_SUBPATH = '/Resources/views';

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
        $variant = $this->resolveVariant($options, 'footer_form');
        if ($variant === 'announcement_bar') {
            return $this->renderPluginTemplate(
                'newsletter',
                [
                    'variant' => 'announcement_bar',
                    'badge'   => (string) ($options['badge'] ?? 'B2B & B2C'),
                    'text'    => (string) ($options['text'] ?? 'Fast dispatch & dedicated B2B support'),
                ],
                null,
                dirname(__DIR__, 2) . self::VIEWS_SUBPATH,
            );
        }
        if ($variant === 'support_hotline') {
            $base = CmsBlockSupport::shopBase($options);
            $rawLinkUrl = trim((string) ($options['link_url'] ?? ($base . '/contact')));

            return $this->renderPluginTemplate(
                'newsletter',
                [
                    'variant'    => 'support_hotline',
                    'title'      => (string) ($options['title'] ?? 'Need assistance?'),
                    'subtitle'   => (string) ($options['subtitle'] ?? 'Our consultants are ready to help.'),
                    'link_url'   => SafeCmsUrlFilter::sanitize($rawLinkUrl, '#'),
                    'link_label' => (string) ($options['link_label'] ?? 'Contact Support'),
                ],
                null,
                dirname(__DIR__, 2) . self::VIEWS_SUBPATH,
            );
        }

        return $this->renderNewsletterForm($options, $variant);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderNewsletterForm(array $options, string $variant): string
    {
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $consentSpecs = NewsletterPluginConsentSpecParser::parse($options['consents'] ?? null);
        $campaigns = $consentSpecs !== []
            ? array_column($consentSpecs, 'campaign')
            : $this->resolveCampaignNames($options);
        $primaryCampaign = $campaigns[0];
        $containerId = preg_replace(
            '/[^A-Za-z0-9_\-]/',
            '',
            (string) ($options['container_id'] ?? 'shop-newsletter-plugin-box'),
        ) ?: 'shop-newsletter-plugin-box';
        $showLastName = $variant !== 'compact'
            && (!array_key_exists('show_last_name', $options) || (bool) $options['show_last_name']);
        $formFields = $this->resolveFormFields($options, $variant, $showLastName);
        [$campaignLabels, $campaignPurposes, $campaignRequired] = $this->resolveConsentDisplayMaps(
            $campaigns,
            $consentSpecs,
            $options,
            $locale,
        );
        $nonEmailFields = $this->buildNonEmailFieldPayloads($formFields);

        $rawAction = trim((string) ($options['action_url'] ?? ($base . '/newsletter/subscribe')));

        return $this->renderPluginTemplate(
            'newsletter',
            [
                'variant'           => $variant,
                'container_id'      => $containerId,
                'campaigns'         => $campaigns,
                'campaign_labels'   => $campaignLabels,
                'campaign_purposes' => $campaignPurposes,
                'campaign_required' => $campaignRequired,
                'single_campaign'   => count($campaigns) === 1,
                'category_code'     => $primaryCampaign,
                'category_label'    => $campaignLabels[$primaryCampaign] ?? $primaryCampaign,
                'form_fields'       => $formFields,
                'non_email_fields'  => $nonEmailFields,
                'non_email_col_cls' => count($nonEmailFields) >= 2 ? 'col-6' : 'col-12',
                'show_last_name'    => $showLastName,
                'form_variant'      => $variant,
                'shop_base'         => $base,
                'current_locale'    => $locale,
                'form_source'       => (string) ($options['source'] ?? 'shop_plugin'),
                'action_url'        => SafeCmsUrlFilter::sanitize($rawAction, $base . '/newsletter/subscribe'),
                'unsub_url'         => $this->configService?->newsletterUnsubscribeUrl()
                    ?? ($base . '/newsletter/unsubscribe'),
                'privacy_href'      => $this->configService?->privacyUrl($locale) ?? ($base . '/privacy-policy'),
                'pow_challenge'     => $this->powChallengeService?->createChallenge(),
                'csrf_token'        => trim((string) ($options['csrf_token'] ?? '')),
                'email_placeholder' => (string) ($options['placeholder'] ?? 'name@example.com'),
                'title'             => (string) ($options['title'] ?? CmsBlockSupport::t(
                    $this->translator,
                    'newsletter_title',
                    'Newsletter',
                    [],
                    $locale,
                )),
                'subtitle'          => (string) ($options['subtitle'] ?? CmsBlockSupport::t(
                    $this->translator,
                    'newsletter_inline_subtitle',
                    'Receive product briefings, seasonal offers, and B2B updates.',
                    [],
                    $locale,
                )),
                'button_label'      => (string) ($options['button_label'] ?? CmsBlockSupport::t(
                    $this->translator,
                    'subscribe_btn',
                    'Subscribe',
                    [],
                    $locale,
                )),
                'unsub_label'       => CmsBlockSupport::t(
                    $this->translator,
                    'footer_newsletter_unsubscribe',
                    'Unsubscribe from newsletter',
                    [],
                    $locale,
                ),
            ],
            'cms/plugins/_newsletter_form.twig',
            dirname(__DIR__, 2) . self::VIEWS_SUBPATH,
        );
    }

    /**
     * @param list<array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }> $formFields
     * @return list<array<string, mixed>>
     */
    private function buildNonEmailFieldPayloads(array $formFields): array
    {
        $out = [];
        foreach ($formFields as $field) {
            if ($field['field_key'] === 'email') {
                continue;
            }
            $key = $field['field_key'];
            $field['input_name'] = in_array($key, ['first_name', 'last_name'], true)
                ? $key
                : ('contact_payload[' . $key . ']');
            $out[] = $field;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $options
     * @return list<string>
     */
    private function resolveCampaignNames(array $options): array
    {
        $raw = $options['campaign_names']
            ?? $options['campaigns']
            ?? $options['category_code']
            ?? $options['category']
            ?? null;
        $parsed = CampaignPublicNameListParser::parse($raw);
        if ($parsed !== []) {
            return $parsed;
        }

        $fallback = CampaignPublicNameListParser::parse(
            $this->configService?->newsletterDefaultCategory() ?? 'Store News',
        );

        return $fallback !== [] ? $fallback : ['Store News'];
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }>
     */
    private function resolveFormFields(array $options, string $variant, bool $showLastName): array
    {
        $rawFields = $options['form_fields'] ?? null;
        $hasExplicit = (is_string($rawFields) && trim($rawFields) !== '')
            || (is_array($rawFields) && $rawFields !== []);
        if ($hasExplicit) {
            return NewsletterPluginFieldSpecParser::parse($rawFields, $showLastName);
        }
        if ($variant === 'compact') {
            return NewsletterPluginFieldSpecParser::parse('email:Email address:1', false);
        }

        return NewsletterPluginFieldSpecParser::defaultFields($showLastName);
    }

    /**
     * @param list<string>                                                                             $campaigns
     * @param list<array{campaign: string, purpose: string, consent_text: string, required: bool}>     $consentSpecs
     * @param array<string, mixed>                                                                     $options
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, bool>}
     */
    private function resolveConsentDisplayMaps(
        array $campaigns,
        array $consentSpecs,
        array $options,
        string $locale,
    ): array {
        if ($consentSpecs === []) {
            $labels = $this->resolveCampaignLabels($campaigns, $options, $locale);
            $req = count($campaigns) === 1 ? [$campaigns[0] => true] : [];

            return [$labels, [], $req];
        }

        $labels = [];
        $purposes = [];
        $required = [];
        $isSingle = count($consentSpecs) === 1;
        foreach ($consentSpecs as $spec) {
            $cmp = $spec['campaign'];
            $labels[$cmp] = $spec['consent_text'] !== ''
                ? $spec['consent_text']
                : $this->translateCampaignLabel($cmp, $isSingle, $locale);
            if ($spec['purpose'] !== '') {
                $purposes[$cmp] = $spec['purpose'];
            }
            $required[$cmp] = $isSingle || $spec['required'];
        }

        return [$labels, $purposes, $required];
    }

    /**
     * @param list<string>         $campaigns
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private function resolveCampaignLabels(array $campaigns, array $options, string $locale): array
    {
        $explicitSingle = trim((string) ($options['category_label'] ?? ''));
        $labels = [];
        foreach ($campaigns as $idx => $campaign) {
            if ($idx === 0 && count($campaigns) === 1 && $explicitSingle !== '') {
                $labels[$campaign] = $explicitSingle;
            } else {
                $labels[$campaign] = $this->translateCampaignLabel($campaign, count($campaigns) === 1, $locale);
            }
        }

        return $labels;
    }

    private function translateCampaignLabel(string $campaign, bool $isSingle, string $locale): string
    {
        if (!$isSingle) {
            return $this->translator?->translate($campaign, [], 'picklist', $locale) ?: $campaign;
        }
        if (in_array(strtolower($campaign), ['store news', 'shop_news'], true)) {
            $defaultConsent = 'Notify me about store news';
            $tr = $this->translator?->translate($defaultConsent, [], 'picklist', $locale) ?? '';

            return $tr !== '' ? $tr : $defaultConsent;
        }

        return CmsBlockSupport::t(
            $this->translator,
            'newsletter_campaign_single_consent',
            'I want to subscribe to: {campaign}',
            ['{campaign}' => $campaign],
            $locale,
        );
    }
}
