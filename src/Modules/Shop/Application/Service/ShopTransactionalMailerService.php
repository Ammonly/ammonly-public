<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Mail\Infrastructure\Repository\SqlSystemMailTemplateRepository;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Application\Service\SystemMailSenderService;
use App\Modules\Mail\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontDashboardAnalyticsRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * Compiles and dispatches localized Tier 4 Shop transactional emails from `#22`
 * (`s_mod_mail_template_records` + `config/mail/default_templates.php`) and `#17` active locales
 * (`StorefrontConfigService::allowedLocales()`) through `SystemMailSenderServiceInterface`.
 */
final readonly class ShopTransactionalMailerService
{
    private const array CODE_MAP = [
        'SHOP_ORDER_CONFIRMATION' => [
            'subject' => 'mail_order_confirmed_subject',
            'intro'   => 'mail_order_confirmed_intro',
            'cta'     => 'mail_order_confirmed_cta',
        ],
        'SHOP_ORDER_PAID' => [
            'subject' => 'mail_order_paid_subject',
            'intro'   => 'mail_order_paid_intro',
            'cta'     => '',
        ],
        'SHOP_ORDER_SHIPPED' => [
            'subject' => 'mail_order_shipped_subject',
            'intro'   => 'mail_order_shipped_intro',
            'cta'     => 'mail_order_shipped_cta',
        ],
        'SHOP_ABANDONED_CART' => [
            'subject' => 'mail_abandoned_cart_subject',
            'intro'   => 'mail_abandoned_cart_intro',
            'cta'     => 'mail_abandoned_cart_cta',
        ],
        'SHOP_RMA_SUBMITTED' => [
            'subject' => 'mail_rma_submitted_subject',
            'intro'   => 'mail_rma_submitted_intro',
            'cta'     => '',
        ],
        'SHOP_RMA_STATUS_UPDATED' => [
            'subject' => 'mail_rma_status_subject',
            'intro'   => 'mail_rma_status_intro',
            'cta'     => '',
        ],
        'SHOP_QUOTE_READY' => [
            'subject' => 'mail_quote_ready_subject',
            'intro'   => 'mail_quote_ready_intro',
            'cta'     => 'mail_quote_ready_cta',
        ],
        'SHOP_REVIEW_INVITATION' => [
            'subject' => 'mail_review_invite_subject',
            'intro'   => 'mail_review_invite_intro',
            'cta'     => 'mail_review_invite_cta',
        ],
        'SHOP_WITHDRAWAL_CONFIRMED' => [
            'subject' => 'mail_withdrawal_subject',
            'intro'   => 'mail_withdrawal_intro',
            'cta'     => '',
        ],
        'SHOP_STOCK_ALERT' => [
            'subject' => 'mail_stock_alert_subject',
            'intro'   => 'mail_stock_alert_intro',
            'cta'     => 'mail_stock_alert_cta',
        ],
        'SHOP_STOCK_ALERT_CONFIRM' => [
            'subject' => 'mail_stock_alert_confirm_subject',
            'intro'   => 'mail_stock_alert_confirm_intro',
            'cta'     => 'mail_stock_alert_confirm_cta',
        ],
    ];

    private string $translationsRoot;
    private SqlStorefrontDashboardAnalyticsRepository $repo;
    private StorefrontConfigService $configService;
    private SqlSystemMailTemplateRepository $mailTemplateRepo;
    private TemplateCompilerService $compiler;

    public function __construct(
        private PDO $pdo,
        private ?SystemMailSenderServiceInterface $mailSender = null,
        ?string $translationsRoot = null,
        ?StorefrontConfigService $configService = null,
        ?SqlSystemMailTemplateRepository $mailTemplateRepo = null,
        ?TemplateCompilerService $compiler = null,
    ) {
        $shopPrefix = AppTier::shop()->prefix();
        $this->translationsRoot = $translationsRoot ?? dirname(__DIR__, 5) . '/resources/translations';
        $this->repo = new SqlStorefrontDashboardAnalyticsRepository($pdo);
        $this->configService = $configService
            ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
        $this->mailTemplateRepo = $mailTemplateRepo ?? new SqlSystemMailTemplateRepository($pdo, $shopPrefix);
        $this->compiler = $compiler ?? new TemplateCompilerService();
    }

    /**
     * @param array<string, scalar|null> $variables
     */
    public function sendTemplate(
        string $code,
        string $toEmail,
        string $toName = '',
        array $variables = [],
        string $locale = ''
    ): bool {
        $shopPrefix = AppTier::shop()->prefix();
        $sent = false;
        $cleanEmail = trim($toEmail);
        if ($cleanEmail !== '' && filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) !== false) {
            $lang = $this->normalizeLocale($locale !== '' ? $locale : $this->configService->defaultLocale());
            $dict = $this->loadEmailDictionary($lang);
            $cleanName = trim($toName);
            $localizedVars = $this->buildLocalizedVariables($code, $cleanName, $variables, $dict);
            $tpl = $this->mailTemplateRepo->resolveTemplateWithDefaults($code, $lang, false);
            if ($tpl === null) {
                error_log(sprintf('[ShopTransactionalMailerService] Unknown mail template code: %s', $code));
            } else {
                $sent = $this->dispatchResolvedTemplate($tpl, $cleanEmail, $cleanName, $localizedVars, $shopPrefix);
            }
        }

        return $sent;
    }

    /**
     * @param array{subject: string, body_html: string} $tpl
     * @param array<string, scalar|null>                $localizedVars
     */
    private function dispatchResolvedTemplate(
        array $tpl,
        string $cleanEmail,
        string $cleanName,
        array $localizedVars,
        string $shopPrefix,
    ): bool {
        $rawSubject = $tpl['subject'] !== '' ? $tpl['subject'] : '{{ email_subject }}';
        $rawHtml = $tpl['body_html'];
        $subject = str_contains($rawSubject, '{%') || str_contains($rawSubject, '|')
            ? trim(html_entity_decode(
                strip_tags($this->compiler->render($rawSubject, $localizedVars)),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ))
            : $this->interpolateText($rawSubject, $localizedVars);
        $htmlBody = str_contains($rawHtml, '{%') || str_contains($rawHtml, '|')
            ? $this->compiler->render($rawHtml, $localizedVars)
            : $this->interpolateHtml($rawHtml, $localizedVars);

        try {
            $sender = $this->mailSender ?? new SystemMailSenderService($this->pdo, tablePrefix: $shopPrefix);

            return $sender->sendRawEmail($cleanEmail, $cleanName, $subject, $htmlBody);
        } catch (Exception $e) {
            error_log('[ShopTransactionalMailerService] sendTemplate failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Dispatches pending Back-in-Stock alerts (`s_mod_stock_alerts_records`) for products currently `is_for_sale = 1`.
     */
    public function dispatchPendingRestockAlerts(string $storeBaseUrl = ''): int
    {
        $rows = $this->repo->fetchPendingRestockAlertRows();
        if ($rows === []) {
            return 0;
        }
        $prefix = $storeBaseUrl !== '' ? rtrim($storeBaseUrl, '/') : '';
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $defaultLocale = $this->configService->defaultLocale();
        $sentCount = 0;

        foreach ($rows as $r) {
            $url = $prefix . '/shop/p/' . rawurlencode((string) $r['slug']);
            $ok = $this->sendTemplate(
                'SHOP_STOCK_ALERT',
                (string) $r['email'],
                '',
                ['product_name' => (string) $r['product_name'], 'product_url' => $url],
                (string) ($r['language_code'] ?? $defaultLocale)
            );
            if ($ok) {
                $this->repo->markRestockAlertDispatched((int) $r['id'], $now);
                $sentCount++;
            }
        }

        return $sentCount;
    }

    private function normalizeLocale(string $locale): string
    {
        $allowed = $this->configService->allowedLocales();
        $fallback = $this->configService->defaultLocale();
        $short = strtolower(substr(trim($locale), 0, 2));

        return in_array($short, $allowed, true) ? $short : $fallback;
    }

    /** @return array<string, string> */
    private function loadEmailDictionary(string $lang): array
    {
        $path = $this->translationsRoot . '/' . $lang . '/shop_part7.php';
        if (!is_file($path)) {
            return [];
        }
        $loaded = require $path;

        return is_array($loaded) ? $loaded : [];
    }

    /**
     * @param array<string, scalar|null> $vars
     * @param array<string, string>      $dict
     * @return array<string, string>
     */
    private function buildLocalizedVariables(string $code, string $toName, array $vars, array $dict): array
    {
        $strVars = [];
        $braceTokens = [];
        foreach ($vars as $k => $v) {
            $s = trim((string) ($v ?? ''));
            $strVars[$k] = $s;
            $braceTokens['{' . $k . '}'] = $s;
        }
        $meta = self::CODE_MAP[$code] ?? ['subject' => '', 'intro' => '', 'cta' => ''];
        $rawSubj = $dict[$meta['subject']] ?? $code;
        $rawIntro = $dict[$meta['intro']] ?? $code;
        $rawCta = $meta['cta'] !== '' ? ($dict[$meta['cta']] ?? 'Open') : '';
        $greeting = $toName !== ''
            ? strtr($dict['mail_greeting_named'] ?? 'Hello {name},', ['{name}' => $toName])
            : ($dict['mail_greeting_generic'] ?? 'Hello,');

        $strVars['email_subject'] = strtr($rawSubj, $braceTokens);
        $strVars['email_greeting'] = $greeting;
        $strVars['email_intro'] = strtr($rawIntro, $braceTokens);
        $strVars['email_cta_label'] = strtr($rawCta, $braceTokens);

        return $strVars;
    }

    /** @param array<string, string> $vars */
    private function interpolateText(string $template, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{{ ' . $k . ' }}'] = $v;
            $map['{{' . $k . '}}'] = $v;
        }

        return trim(strtr($template, $map));
    }

    /** @param array<string, string> $vars */
    private function interpolateHtml(string $template, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $safe = htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $map['{{ ' . $k . ' }}'] = $safe;
            $map['{{' . $k . '}}'] = $safe;
        }

        return strtr($template, $map);
    }
}
