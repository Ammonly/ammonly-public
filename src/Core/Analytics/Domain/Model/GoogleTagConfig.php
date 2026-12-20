<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Analytics\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Google Tag / Google Tag Manager value object (`GTM-*`, `G-*`, `GT-*`, `AW-*`, `DC-*`) across all tiers.
 *
 * Accepts either a short identifier (e.g. `GTM-XXXXXXX` or `G-XXXXXXXXXX`) or a pasted snippet,
 * enforces strict allowlist regex validation to prevent XSS/script injection, defaults `consentMode`
 * to `true` (GDPR / ePrivacy / Google Consent Mode v2 fail-close `denied`), and builds `<head>` loader
 * and optional `<body>` `<noscript>` URLs.
 */
final readonly class GoogleTagConfig
{
    public const string MODE_AUTO = 'auto';
    public const string MODE_GTM = 'gtm';
    public const string MODE_GTAG = 'gtag';

    private const string TAG_ID_PATTERN = '/^(?:GTM|G|GT|AW|DC)-[A-Z0-9]{4,24}$/';
    private const string EMBEDDED_URL_ID_PATTERN =
        '/(?:gtm\.js|gtag\/js|ns\.html)\?(?:[^"\'\s<>]*&)?id=((?:GTM|G|GT|AW|DC)-[a-z0-9]{4,24})\b/i';
    private const string EMBEDDED_CALL_ID_PATTERN =
        '/\bgtag\s*\(\s*[\'"]config[\'"]\s*,\s*[\'"]((?:GTM|G|GT|AW|DC)-[a-z0-9]{4,24})[\'"]/i';
    private const string DATA_LAYER_PATTERN = '/^[a-zA-Z_$][a-zA-Z0-9_$]{0,63}$/';
    private const array FORBIDDEN_DATA_LAYERS = [
        '__proto__', 'prototype', 'constructor', 'window', 'document',
        'location', 'top', 'parent', 'self', 'globalthis', 'eval', 'function',
    ];

    /**
     * @param list<string> $connectOrigins Validated HTTPS CSP `connect-src` origins.
     */
    public function __construct(
        public string $tagId,
        public string $mode,
        public string $scriptBaseUrl,
        public string $scriptOrigin,
        public array $connectOrigins = [],
        public string $dataLayerName = 'dataLayer',
        public bool $consentMode = true,
        public bool $renderNoscript = true,
    ) {
    }

    /**
     * Extracts and validates a canonical uppercase Google Tag / Container ID from short input or pasted HTML.
     */
    public static function extractTagId(string $rawInput): string
    {
        $trimmed = strtoupper(trim($rawInput));
        if ($trimmed !== '' && preg_match(self::TAG_ID_PATTERN, $trimmed) === 1) {
            return $trimmed;
        }
        foreach ([self::EMBEDDED_URL_ID_PATTERN, self::EMBEDDED_CALL_ID_PATTERN] as $pattern) {
            if (preg_match($pattern, $rawInput, $matches) === 1) {
                $candidate = strtoupper($matches[1]);
                if (preg_match(self::TAG_ID_PATTERN, $candidate) === 1) {
                    return $candidate;
                }
            }
        }

        return '';
    }

    /**
     * Resolves concrete loader mode (`gtm` or `gtag`) from explicit mode or tag prefix.
     */
    public static function resolveMode(string $tagId, string $requestedMode = self::MODE_AUTO): string
    {
        $norm = strtolower(trim($requestedMode));
        if ($norm === self::MODE_GTM || $norm === self::MODE_GTAG) {
            return $norm;
        }

        return str_starts_with(strtoupper(trim($tagId)), 'GTM-') ? self::MODE_GTM : self::MODE_GTAG;
    }

    /**
     * Sanitizes optional custom `dataLayer` global variable identifier.
     */
    public static function sanitizeDataLayerName(string $rawName): string
    {
        $trimmed = trim($rawName);
        if (
            $trimmed === ''
            || in_array(strtolower($trimmed), self::FORBIDDEN_DATA_LAYERS, true)
            || preg_match(self::DATA_LAYER_PATTERN, $trimmed) !== 1
        ) {
            return 'dataLayer';
        }

        return $trimmed;
    }

    public function loaderUrl(): string
    {
        $scriptPath = $this->mode === self::MODE_GTM ? '/gtm.js' : '/gtag/js';
        $query = ['id' => $this->tagId];
        if ($this->dataLayerName !== 'dataLayer') {
            $query['l'] = $this->dataLayerName;
        }

        return rtrim($this->scriptBaseUrl, '/') . $scriptPath . '?' . http_build_query($query);
    }

    public function noscriptIframeUrl(): ?string
    {
        if ($this->mode !== self::MODE_GTM || !$this->renderNoscript) {
            return null;
        }

        return rtrim($this->scriptBaseUrl, '/') . '/ns.html?' . http_build_query(['id' => $this->tagId]);
    }

    /**
     * Builds the JSON-serializable client bootstrap configuration consumed by `google-tag-init.js`.
     *
     * @param array<string, mixed> $consentState
     * @return array<string, mixed>
     */
    public function toClientBootstrapPayload(array $consentState = [], bool $enforceConsentMode = false): array
    {
        return [
            'tag_id'        => $this->tagId,
            'mode'          => $this->mode,
            'script_origin' => $this->scriptOrigin,
            'loader_url'    => $this->loaderUrl(),
            'data_layer'    => $this->dataLayerName,
            'consent_mode'  => $this->consentMode || $enforceConsentMode,
            'consent'       => [
                'functional' => (bool) ($consentState['functional'] ?? false),
                'analytics'  => (bool) ($consentState['analytics'] ?? false),
                'marketing'  => (bool) ($consentState['marketing'] ?? false),
            ],
        ];
    }
}
