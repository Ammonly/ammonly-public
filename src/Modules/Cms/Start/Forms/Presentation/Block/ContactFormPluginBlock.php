<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Interactive Storefront Contact & B2B Inquiry Form Plugin Block (`{{ plugin:contact_form }}`).
 *
 * Renders via `shop/partials/contact_form.twig` when Twig is injected (including CSRF token and i18n),
 * with a clean accessible HTML fallback when rendered standalone in unit/CLI contexts.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class ContactFormPluginBlock implements BlockInterface
{
    private const string REQUIRED_LABEL_CLOSE = ' *</label>';

    public function __construct(
        private ?TwigEnvironment $twig = null,
        private ?CmsConfigService $configService = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $defaultLang = $this->configService?->defaultLocale() ?? 'en';
        $lang = strtolower(trim((string) ($options['language_code'] ?? $defaultLang)));
        if ($this->twig !== null && $this->twig->getLoader()->exists('cms/partials/contact_form.twig')) {
            return $this->twig->render('cms/partials/contact_form.twig', [
                'storefront_config' => $this->configService?->toTwigArray($lang) ?? [],
                'contact_submitted' => false,
                'error_msg'         => null,
                'form_data'         => [],
            ]);
        }

        $title = htmlspecialchars(
            (string) ($options['title'] ?? $this->t('contact_form_title', 'Send Us a Message', $lang)),
            ENT_QUOTES,
            'UTF-8'
        );
        $privacySlug = $this->configService?->privacyPageSlug($lang) ?? 'privacy-policy';
        $privacyHref = htmlspecialchars('/cms/' . ltrim($privacySlug, '/'), ENT_QUOTES, 'UTF-8');
        $csrfToken = trim((string) ($options['csrf_token'] ?? ''));
        $csrfHtml = $csrfToken !== ''
            ? '<input type="hidden" name="_csrf" value="' . htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') . '">'
            : '';

        $nameLbl = htmlspecialchars($this->t('contact_name_label', 'Full name / Company', $lang), ENT_QUOTES, 'UTF-8');
        $emailLbl = htmlspecialchars($this->t('contact_email_label', 'Email address', $lang), ENT_QUOTES, 'UTF-8');
        $subjLbl = htmlspecialchars($this->t('contact_subject_label', 'Topic', $lang), ENT_QUOTES, 'UTF-8');
        $msgLbl = htmlspecialchars($this->t('contact_message_label', 'Your message', $lang), ENT_QUOTES, 'UTF-8');
        $consentTxt = htmlspecialchars(
            $this->t(
                'contact_privacy_consent',
                'I consent to processing my contact details to handle this inquiry under the Privacy Policy.',
                $lang
            ),
            ENT_QUOTES,
            'UTF-8'
        );
        $btnLbl = htmlspecialchars($this->t('contact_submit_btn', 'Send Message', $lang), ENT_QUOTES, 'UTF-8');

        return '<section class="shop-contact-plugin shop-surface-card p-4 rounded-4 my-4">'
            . '<h3 class="h5 fw-bold shop-text-heading mb-3">' . $title . '</h3>'
            . '<form action="/cms/contact/submit" method="POST" hx-post="/cms/contact/submit" '
            . 'hx-target="closest .shop-contact-plugin" hx-swap="outerHTML" data-shop-htmx-form>'
            . $csrfHtml
            . '<div class="row g-3">'
            . '<div class="col-md-6"><label class="form-label small fw-bold" for="cf-name">'
            . $nameLbl . self::REQUIRED_LABEL_CLOSE
            . '<input type="text" id="cf-name" name="name" class="form-control shop-input" required></div>'
            . '<div class="col-md-6"><label class="form-label small fw-bold" for="cf-email">'
            . $emailLbl . self::REQUIRED_LABEL_CLOSE
            . '<input type="email" id="cf-email" name="email" class="form-control shop-input" required></div>'
            . '<div class="col-12"><label class="form-label small fw-bold" for="cf-subj">'
            . $subjLbl . self::REQUIRED_LABEL_CLOSE
            . '<input type="text" id="cf-subj" name="subject" class="form-control shop-input" required></div>'
            . '<div class="col-12"><label class="form-label small fw-bold" for="cf-msg">'
            . $msgLbl . self::REQUIRED_LABEL_CLOSE
            . '<textarea id="cf-msg" name="message" class="form-control shop-input" rows="4" required></textarea></div>'
            . '<div class="col-12"><div class="form-check">'
            . '<input class="form-check-input" type="checkbox" id="cf-priv" name="privacy_accepted" value="1" required>'
            . '<label class="form-check-label extra-small shop-text-muted" for="cf-priv">'
            . '<a href="' . $privacyHref . '" class="text-info">' . $consentTxt . '</a></label></div></div>'
            . '<div class="col-12 text-end"><button type="submit" class="btn btn-primary-glow rounded-pill px-4">'
            . $btnLbl . '</button></div></div></form></section>';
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
