<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Forms\ContactForm\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Interactive Storefront Contact & B2B Inquiry Form Page Plugin (`{{ plugin:contact_form }}`).
 */
final readonly class ContactFormPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'card'];

    public function __construct(
        ?TwigEnvironment $twig = null,
        private ?CmsConfigService $configService = null,
        ?TranslatorInterface $translator = null,
        private ?PowChallengeService $powChallengeService = null,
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
        $defaultLang = $this->configService?->defaultLocale() ?? 'en';
        $lang = strtolower(trim((string) ($options['language_code'] ?? $defaultLang)));
        $pow = is_array($options['pow_challenge'] ?? null)
            ? $options['pow_challenge']
            : $this->powChallengeService?->createChallenge();

        if ($this->twig !== null && $this->twig->getLoader()->exists('cms/partials/contact_form.twig')) {
            return $this->twig->render('cms/partials/contact_form.twig', [
                'storefront_config' => $this->configService?->toTwigArray($lang) ?? [],
                'contact_submitted' => false,
                'error_msg'         => null,
                'form_data'         => [],
                'pow_challenge'     => $pow,
            ]);
        }

        $privacySlug = $this->configService?->privacyPageSlug($lang) ?? 'privacy-policy';

        return $this->renderPluginTemplate(
            'contact_form',
            [
                'variant'       => $this->resolveVariant($options),
                'title'         => (string) ($options['title'] ?? $this->t(
                    'contact_form_title',
                    'Send Us a Message',
                    $lang,
                )),
                'privacy_href'  => '/cms/' . ltrim($privacySlug, '/'),
                'csrf_token'    => trim((string) ($options['csrf_token'] ?? '')),
                'pow_challenge' => is_array($pow) ? $pow : null,
                'labels'        => [
                    'name'    => $this->t('contact_name_label', 'Full name / Company', $lang),
                    'email'   => $this->t('contact_email_label', 'Email address', $lang),
                    'subject' => $this->t('contact_subject_label', 'Topic', $lang),
                    'message' => $this->t('contact_message_label', 'Your message', $lang),
                    'consent' => $this->t(
                        'contact_privacy_consent',
                        'I consent to processing my contact details to handle this inquiry under the Privacy Policy.',
                        $lang,
                    ),
                    'submit'  => $this->t('contact_submit_btn', 'Send Message', $lang),
                ],
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    private function t(string $key, string $fallback, string $locale): string
    {
        if ($this->translator === null) {
            return $fallback;
        }
        $translated = $this->translator->translate($key, [], 'cms', $locale);

        return $translated !== $key && $translated !== '' ? $translated : $fallback;
    }
}
