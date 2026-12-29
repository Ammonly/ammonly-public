<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Dispatches localized Storefront Newsletter Double Opt-In and Unsubscribe confirmation emails
 * with trusted-host URLs and RFC 8058 One-Click Unsubscribe MIME headers.
 *
 * @package App\Modules\Cms\Start\Forms\Application\Service
 */
final readonly class CmsNewsletterMailerService
{
    public const string TEMPLATE_DOI = 'CMS_NEWSLETTER_DOI';
    public const string TEMPLATE_WELCOME = 'CMS_NEWSLETTER_SUBSCRIBED_WELCOME';
    public const string TEMPLATE_UNSUBSCRIBE = 'CMS_NEWSLETTER_UNSUBSCRIBE_CONFIRM';
    public const string TEMPLATE_UNSUBSCRIBED_NOTICE = 'CMS_NEWSLETTER_UNSUBSCRIBED_NOTICE';

    private string $translationsDir;

    public function __construct(
        private SystemMailSenderServiceInterface $mailSender,
        private CmsNewsletterTokenService $tokenService,
        private CmsConfigService $configService,
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
        private ?TranslatorInterface $translator = null,
        ?string $translationsDir = null
    ) {
        $this->translationsDir = $translationsDir ?? dirname(__DIR__, 7) . '/resources/translations';
    }

    /**
     * @param list<string> $categoryLabels
     */
    public function sendDoiConfirmationEmail(
        string $email,
        string $firstName,
        string $rawToken,
        array $categoryLabels,
        string $locale = 'en',
        ?string $requestHost = null,
        string $oneClickScope = '*'
    ): bool {
        $normLocale = $this->normalizeLocale($locale);
        $baseUrl = $this->resolveSafeBaseUrl($requestHost);
        $confirmUrl = str_starts_with($rawToken, 'share:')
            ? ($baseUrl . '/cms/s/' . rawurlencode(substr($rawToken, 6)))
            : ($baseUrl . '/cms/newsletter/confirm?token=' . rawurlencode($rawToken));
        $signedUnsub = $this->tokenService->createUnsubscribeConfirmToken($email, $oneClickScope);
        $unsubscribeUrl = $baseUrl . '/cms/newsletter/unsubscribe/confirm?token=' . rawurlencode($signedUnsub);
        $headers = $this->buildRfc8058Headers($baseUrl, $email, $oneClickScope);
        $ttlHours = $this->configService->newsletterDoiTtlHours();
        $appName = $this->configService->appName();
        $displayName = trim($firstName) !== '' ? trim($firstName) : $email;

        $vars = [
            'app_name'                  => $appName,
            'email_subject'             => $this->tr(
                'newsletter_email_doi_subject',
                $normLocale,
                ['{shop}' => $appName]
            ),
            'email_heading'             => $this->tr('newsletter_email_doi_heading', $normLocale),
            'email_greeting'            => $this->tr(
                'newsletter_email_greeting',
                $normLocale,
                ['{name}' => $displayName]
            ),
            'email_intro'               => $this->tr('newsletter_email_doi_intro', $normLocale, ['{shop}' => $appName]),
            'email_category_title'      => $this->tr('newsletter_email_categories_label', $normLocale),
            'category_labels'           => implode(', ', $categoryLabels),
            'email_cta_label'           => $this->tr('newsletter_email_doi_cta', $normLocale),
            'confirm_url'               => $confirmUrl,
            'email_ttl_notice'          => $this->tr(
                'newsletter_email_ttl_notice',
                $normLocale,
                ['{hours}' => (string) $ttlHours]
            ),
            'email_fallback_label'      => $this->tr('newsletter_email_fallback_label', $normLocale),
            'email_ignore_notice'       => $this->tr('newsletter_email_ignore_notice', $normLocale),
            'email_footer_unsub_prefix' => $this->tr('newsletter_email_footer_unsub_prefix', $normLocale),
            'email_footer_unsub_label'  => $this->tr('newsletter_email_footer_unsub_label', $normLocale),
            'unsubscribe_url'           => $unsubscribeUrl,
            'unsubscribe_confirm_url'   => $unsubscribeUrl,
        ];

        return $this->mailSender->sendTemplateEmail(
            recipientEmail: $email,
            recipientName: $displayName,
            templateCode: self::TEMPLATE_DOI,
            variables: $vars,
            locale: $normLocale,
            headers: $headers
        );
    }

    /**
     * @param list<string> $activeCategoryLabels
     */
    public function sendUnsubscribeConfirmationEmail(
        string $email,
        string $firstName,
        string $rawToken,
        array $activeCategoryLabels,
        string $locale = 'en',
        ?string $requestHost = null
    ): bool {
        $normLocale = $this->normalizeLocale($locale);
        $baseUrl = $this->resolveSafeBaseUrl($requestHost);
        $confirmUrl = str_starts_with($rawToken, 'share:')
            ? ($baseUrl . '/cms/s/' . rawurlencode(substr($rawToken, 6)))
            : ($baseUrl . '/cms/newsletter/unsubscribe/confirm?token=' . rawurlencode($rawToken));
        $headers = $this->buildRfc8058Headers($baseUrl, $email, '*');
        $ttlHours = $this->configService->newsletterUnsubTokenTtlHours();
        $appName = $this->configService->appName();
        $displayName = trim($firstName) !== '' ? trim($firstName) : $email;

        $vars = [
            'app_name'             => $appName,
            'email_subject'        => $this->tr(
                'newsletter_email_unsub_subject',
                $normLocale,
                ['{shop}' => $appName]
            ),
            'email_heading'        => $this->tr('newsletter_email_unsub_heading', $normLocale),
            'email_greeting'       => $this->tr('newsletter_email_greeting', $normLocale, ['{name}' => $displayName]),
            'email_intro'          => $this->tr('newsletter_email_unsub_intro', $normLocale, ['{shop}' => $appName]),
            'email_category_title' => $this->tr('newsletter_email_active_categories_label', $normLocale),
            'category_labels'      => implode(', ', $activeCategoryLabels),
            'email_cta_label'      => $this->tr('newsletter_email_unsub_cta', $normLocale),
            'confirm_url'          => $confirmUrl,
            'email_ttl_notice'     => $this->tr(
                'newsletter_email_ttl_notice',
                $normLocale,
                ['{hours}' => (string) $ttlHours]
            ),
            'email_fallback_label' => $this->tr('newsletter_email_fallback_label', $normLocale),
            'email_ignore_notice'  => $this->tr('newsletter_email_unsub_ignore_notice', $normLocale),
        ];

        return $this->mailSender->sendTemplateEmail(
            recipientEmail: $email,
            recipientName: $displayName,
            templateCode: self::TEMPLATE_UNSUBSCRIBE,
            variables: $vars,
            locale: $normLocale,
            headers: $headers
        );
    }

    /**
     * Builds the canonical Storefront RFC 8058 One-Click Unsubscribe URL shared across Shop and CRM campaigns.
     */
    public static function buildRfc8058OneClickUrl(string $baseUrl, string $signedOneClickToken): string
    {
        return rtrim($baseUrl, '/')
            . '/cms/newsletter/one-click-unsubscribe?token='
            . rawurlencode($signedOneClickToken);
    }

    /**
     * Formats RFC 8058 One-Click Unsubscribe MIME headers (`List-Unsubscribe` + `List-Unsubscribe-Post`).
     *
     * @return array{List-Unsubscribe: string, List-Unsubscribe-Post: string}
     */
    public static function formatRfc8058Headers(string $oneClickUrl): array
    {
        return [
            'List-Unsubscribe'      => '<' . $oneClickUrl . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }

    /**
     * Builds RFC 8058 One-Click Unsubscribe headers (`List-Unsubscribe` + `List-Unsubscribe-Post`).
     *
     * @return array<string, string>
     */
    public function buildRfc8058Headers(string $baseUrl, string $email, string $scope = '*'): array
    {
        $signed = $this->tokenService->createOneClickToken($email, $scope);

        return self::formatRfc8058Headers(self::buildRfc8058OneClickUrl($baseUrl, $signed));
    }

    public function resolveSafeBaseUrl(?string $requestHost = null): string
    {
        if ($requestHost !== null && $requestHost !== '' && $this->trustedDomainService->isHostTrusted($requestHost)) {
            $cleanHost = strtolower(trim(explode(':', $requestHost)[0]));
            return 'https://' . $cleanHost;
        }

        $allowed = $this->trustedDomainService->getAllowedDomains();
        $primaryHost = $allowed[0] ?? 'localhost';

        return 'https://' . strtolower(trim($primaryHost));
    }

    public function translateCategoryLabel(string $rawLabel, string $locale = 'en'): string
    {
        $normLocale = $this->normalizeLocale($locale);
        $translated = $this->translator?->translate($rawLabel, [], 'picklist', $normLocale) ?? $rawLabel;
        if ($translated === $rawLabel) {
            $catalog = $this->loadCatalog($normLocale);
            $translated = $catalog[$rawLabel] ?? $rawLabel;
        }

        return $translated;
    }

    /**
     * @param array<string, string> $replacements
     */
    private function tr(string $key, string $locale, array $replacements = []): string
    {
        $translated = $this->translator?->translate($key, [], 'cms', $locale) ?? $key;
        if ($translated === $key) {
            $catalog = $this->loadCatalog($locale);
            $translated = $catalog[$key] ?? $this->loadCatalog('en')[$key] ?? $key;
        }

        return $replacements !== [] ? strtr($translated, $replacements) : $translated;
    }

    /**
     * @return array<string, string>
     */
    private function loadCatalog(string $locale): array
    {
        $baseDir = rtrim($this->translationsDir, '/\\') . '/' . $locale;
        $merged = [];
        $shards = [
            $baseDir . '/shop_part2.php',
            $baseDir . '/shop_part3.php',
            $baseDir . '/shop_part18.php',
            $baseDir . '/picklist_part2.php',
        ];
        foreach ($shards as $file) {
            if (!is_file($file)) {
                continue;
            }
            /** @var mixed $data */
            $data = require $file;
            if (is_array($data)) {
                foreach ($data as $k => $v) {
                    if (is_string($k) && is_string($v)) {
                        $merged[$k] = $v;
                    }
                }
            }
        }

        return $merged;
    }

    private function normalizeLocale(string $locale): string
    {
        $clean = strtolower(substr(trim($locale), 0, 2));

        return preg_match('/^[a-z]{2}$/', $clean) === 1 ? $clean : $this->configService->newsletterDefaultLanguage();
    }
}
