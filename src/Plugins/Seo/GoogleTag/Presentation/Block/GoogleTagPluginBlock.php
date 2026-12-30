<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Seo\GoogleTag\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Analytics\Application\Service\GoogleTagConfigResolver;
use App\Core\Analytics\Domain\Model\GoogleTagConfig;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Security\Csp\CspDynamicPolicyInterface;
use App\Core\Security\Csp\CspNonceManagerInterface;
use App\Core\Security\Csp\TwigCspExtension;
use App\Core\Tier\Domain\Model\AppTier;
use DateTimeImmutable;
use Exception;
use Twig\Environment as TwigEnvironment;

/**
 * Universal Multi-Tier (`Tier 1..N`) `<head>` Page Plugin (`google_tag`) rendering Google Tag Manager
 * (`gtm.js`) or Google Tag (`gtag/js`) with CSP Level 3 nonce/origin registration, W3C Trusted Types support,
 * auth-screen isolation, nonce-scoped request deduplication, and Google Consent Mode v2 synchronization.
 */
final class GoogleTagPluginBlock implements BlockInterface, RequestMemoryResettableInterface
{
    private const string PLUGIN_KEY = 'google_tag';
    private const string SENSITIVE_PATH_REGEX =
        '#(?:^|/)(?:login|logout|auth|mfa|forgot-password|reset-password|password-reset|register)(?:/|$)#i';

    /** @var array<string, bool> */
    private array $renderedTagIds = [];
    private string $lastSeenNonce = '';

    public function __construct(
        private readonly GoogleTagConfigResolver $resolver = new GoogleTagConfigResolver(),
        private readonly ?TwigEnvironment $twig = null,
        private readonly ?CspDynamicPolicyInterface $cspPolicy = null,
        private readonly bool $enforceConsentMode = false,
    ) {
    }

    public function resetRequestMemory(): void
    {
        $this->renderedTagIds = [];
        $this->lastSeenNonce = '';
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if ($this->isSensitiveAuthRoute($options) || !$this->isWithinSchedule($options)) {
            return '';
        }

        $this->syncRequestNonceScope();
        $config = $this->resolver->resolve($options);
        if ($config === null || isset($this->renderedTagIds[$config->tagId])) {
            return '';
        }
        $this->renderedTagIds[$config->tagId] = true;

        $consentState = $this->extractConsentState($options);
        $hasConsent = !empty($consentState['analytics']) || !empty($consentState['marketing']);
        $this->registerCspAllowlist($config, $hasConsent);
        if ($hasConsent) {
            $this->registerNoscriptBodyStart($config, $options);
        }

        $viewContext = [
            'script_origin' => $config->scriptOrigin,
            'client_config' => $config->toClientBootstrapPayload($consentState, $this->isShopTier($options)),
        ];

        return $this->renderViaTwig($viewContext) ?? $this->renderBootstrapMarkup($viewContext);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function isSensitiveAuthRoute(array $options): bool
    {
        $globals = $this->twig !== null ? $this->twig->getGlobals() : [];
        if (!empty($options['is_shop_auth']) || !empty($globals['is_shop_auth'])) {
            return true;
        }
        $rawPath = (string) ($options['current_path'] ?? $globals['current_path'] ?? ($_SERVER['REQUEST_URI'] ?? ''));
        $cleanPath = (string) strtok($rawPath, '?');

        return $cleanPath !== '' && preg_match(self::SENSITIVE_PATH_REGEX, $cleanPath) === 1;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function isWithinSchedule(array $options): bool
    {
        $now = (new DateTimeImmutable())->getTimestamp();
        $pubUp = trim((string) ($options['publish_up'] ?? ''));
        if ($pubUp !== '' && ($tsUp = strtotime($pubUp)) !== false && $now < $tsUp) {
            return false;
        }
        $pubDown = trim((string) ($options['publish_down'] ?? ''));

        return !($pubDown !== '' && ($tsDown = strtotime($pubDown)) !== false && $now > $tsDown);
    }

    private function syncRequestNonceScope(): void
    {
        $nonce = $this->resolveCurrentNonce();
        if ($nonce !== '' && $nonce !== $this->lastSeenNonce) {
            $this->renderedTagIds = [];
            $this->lastSeenNonce = $nonce;
        }
    }

    private function resolveCurrentNonce(): string
    {
        if ($this->cspPolicy instanceof CspNonceManagerInterface) {
            return $this->cspPolicy->getNonce();
        }
        if ($this->twig !== null && $this->twig->hasExtension(TwigCspExtension::class)) {
            return $this->twig->getExtension(TwigCspExtension::class)->getNonceManager()->getNonce();
        }

        return '';
    }

    private function registerCspAllowlist(GoogleTagConfig $config, bool $allowNoscriptFrame): void
    {
        $policy = $this->resolveCspPolicy();
        if ($policy === null) {
            return;
        }
        $policy->allowScriptOrigin($config->scriptOrigin);
        $policy->allowTrustedTypesPolicy('goog#html');
        foreach ($config->connectOrigins as $origin) {
            $policy->allowConnectOrigin($origin);
        }
        if ($allowNoscriptFrame && $config->noscriptIframeUrl() !== null) {
            $policy->allowFrameOrigin($config->scriptOrigin);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function isShopTier(array $options): bool
    {
        if ($this->enforceConsentMode) {
            return true;
        }
        $globals = $this->twig !== null ? $this->twig->getGlobals() : [];
        $tier = strtolower(trim((string) ($options['active_tier'] ?? $globals['active_tier'] ?? '')));
        $tierObj = $tier !== '' ? AppTier::tryFromProfile($tier) : null;
        if ($tierObj !== null && $tierObj->hasCapability('cms')) {
            return true;
        }
        $profile = defined('AMMONLY_APP_PROFILE')
            ? (string) constant('AMMONLY_APP_PROFILE')
            : (string) ($_SERVER['AMMONLY_APP_PROFILE'] ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? ''));

        return AppTier::tryFromProfile(strtolower(trim($profile)))?->hasCapability('cms') === true;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function registerNoscriptBodyStart(GoogleTagConfig $config, array $options): void
    {
        $noscriptUrl = $config->noscriptIframeUrl();
        $hook = $options['register_body_start'] ?? null;
        if ($noscriptUrl === null || !is_callable($hook)) {
            return;
        }

        $safeSrc = htmlspecialchars($noscriptUrl, ENT_QUOTES, 'UTF-8');
        $noscriptHtml = '<noscript><iframe src="' . $safeSrc . '" height="0" width="0" '
            . 'class="d-none" title="Google Tag Manager" sandbox=""></iframe></noscript>';
        $hook('google_tag_noscript_' . $config->tagId, $noscriptHtml);
    }

    private function resolveCspPolicy(): ?CspDynamicPolicyInterface
    {
        if ($this->cspPolicy !== null) {
            return $this->cspPolicy;
        }
        if ($this->twig !== null && $this->twig->hasExtension(TwigCspExtension::class)) {
            $manager = $this->twig->getExtension(TwigCspExtension::class)->getNonceManager();

            return $manager instanceof CspDynamicPolicyInterface ? $manager : null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function extractConsentState(array $options): array
    {
        $privacy = is_array($options['cms_privacy'] ?? null) ? $options['cms_privacy'] : [];
        if ($privacy === [] && $this->twig !== null) {
            $globals = $this->twig->getGlobals();
            $privacy = is_array($globals['cms_privacy'] ?? null) ? $globals['cms_privacy'] : [];
        }

        return is_array($privacy['consent'] ?? null) ? $privacy['consent'] : [];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function renderViaTwig(array $ctx): ?string
    {
        if ($this->twig === null) {
            return null;
        }
        $key = self::PLUGIN_KEY;
        $candidates = [
            "plugins/{$key}/default.twig",
            'layouts/partials/google_tag.twig',
            "@Plugin_{$key}/default.twig",
        ];
        foreach ($candidates as $template) {
            if (!$this->twig->getLoader()->exists($template)) {
                continue;
            }
            try {
                return $this->twig->render($template, $ctx);
            } catch (Exception $e) {
                error_log('[GoogleTagPluginBlock] Twig render fallback: ' . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function renderBootstrapMarkup(array $ctx): string
    {
        $nonceAttr = '';
        if ($this->twig !== null && $this->twig->hasExtension(TwigCspExtension::class)) {
            $nonceAttr = ' ' . $this->twig->getExtension(TwigCspExtension::class)->renderNonceAttr();
        }
        $json = (string) json_encode(
            $ctx['client_config'] ?? [],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $safeOrigin = htmlspecialchars((string) ($ctx['script_origin'] ?? ''), ENT_QUOTES, 'UTF-8');

        return '<meta name="ammonly-trusted-script-origins" content="' . $safeOrigin . '">'
            . '<script type="application/json" id="ammonly-google-tag-config">' . $json . '</script>'
            . '<script' . $nonceAttr . ' defer src="/assets/js/google-tag-init.js"></script>';
    }
}
