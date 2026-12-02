<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Security\TrustedDomainService;

/**
 * Enforces prompt length bounds, redacts accidentally pasted secrets before audit logging,
 * and strips Markdown Image Exfiltration (`![]()`) + untrusted external URLs from AI responses.
 *
 * @package App\Core\Assistant\Application\Security
 */
final readonly class AiOutputAndPromptSanitizer
{
    public function __construct(
        private AiRuntimeLimitsConfig $limitsConfig = new AiRuntimeLimitsConfig(),
        private TrustedDomainService $trustedDomainService = new TrustedDomainService(),
    ) {
    }

    public function validateAndNormalizePrompt(AppTier $currentTier, string $rawPrompt): string
    {
        $clean = trim(str_replace("\0", '', $rawPrompt));
        if ($clean === '') {
            throw new AiCopilotException('Prompt message cannot be empty.', 'ai_empty_prompt', 422);
        }
        $maxChars = $this->limitsConfig->maxPromptChars($currentTier);
        if (mb_strlen($clean, 'UTF-8') > $maxChars) {
            throw new AiCopilotException(
                sprintf('Prompt exceeds maximum configured length of %d characters.', $maxChars),
                'ai_prompt_too_long',
                422
            );
        }

        return $clean;
    }

    /**
     * Masks bearer tokens, API keys, PEM blocks, and password literals before storing in `logs_ai_chat`.
     */
    public function redactPromptForAudit(string $prompt): string
    {
        $patterns = [
            '/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?-----END [A-Z0-9 ]*PRIVATE KEY-----/is' => '[REDACTED_PEM_KEY]',
            '/\b(Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i'                                         => '$1[REDACTED_TOKEN]',
            '/\b(sk-[A-Za-z0-9_\-]{16,}|AIza[0-9A-Za-z\-_]{20,}|ghp_[A-Za-z0-9]{20,})\b/'    => '[REDACTED_API_KEY]',
            '/((?:password|passwd|pwd|api_key|secret|access_token)\s*[:=]\s*)([^\s,;]{4,})/iu' => '$1[REDACTED_SECRET]',
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $prompt);
    }

    /**
     * Sanitizes untrusted third-party WebClips sent by the Ammonly Browser Extension before LLM injection.
     */
    public function sanitizeExternalWebClip(?string $rawClip): string
    {
        if ($rawClip === null || trim($rawClip) === '') {
            return '';
        }
        $clean = str_replace(
            ["\0", '<untrusted_external_web_clip', '</untrusted_external_web_clip'],
            ['', '[clip-tag', '[/clip-tag'],
            $rawClip
        );
        $clean = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $clean) ?? '';
        $clean = strip_tags($clean);
        $clean = $this->redactPromptForAudit($clean);

        return mb_substr(trim($clean), 0, 8000, 'UTF-8');
    }

    /**
     * Neutralizes Indirect Prompt Injection exfiltration channels (external Markdown images, raw HTML,
     * `javascript:` URIs, and untrusted external URLs) in assistant output.
     */
    public function sanitizeAssistantMarkdown(string $rawMarkdown): string
    {
        $text = str_replace("\0", '', $rawMarkdown);

        // 1. Strip ALL Markdown images `![alt](url)` (blocks zero-click Markdown Image Exfiltration)
        $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '[external image blocked]', $text);

        // 2. Strip raw HTML / script / SVG / img tags
        $text = (string) preg_replace('/<(script|iframe|object|embed|svg|style)\b[^>]*>.*?<\/\1>/is', '', $text);
        $text = strip_tags($text);

        // 3. Filter Markdown links `[label](url)` — allow relative `/...` or TrustedDomainService hosts only
        $text = (string) preg_replace_callback(
            '/\[([^\]]+)\]\(([^)\s]+)(?:\s+"[^"]*")?\)/u',
            function (array $m): string {
                $label = $m[1];
                $url = trim($m[2]);
                if ($this->isSafeLinkTarget($url)) {
                    return sprintf('[%s](%s)', $label, $url);
                }

                return $label . ' [external link removed]';
            },
            $text
        );

        return trim($text);
    }

    /**
     * Sanitizes and bounds structured `ui_cards` (`kpi`, `table`, `breakdown`) emitted by LLM responses.
     *
     * @param array<string, string> $moduleRoutes Canonical `module_name => route_url` map for the active tier.
     * @return list<array<string, mixed>>
     */
    public function sanitizeUiCards(mixed $raw, array $moduleRoutes = []): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $cards = [];
        foreach (array_slice($raw, 0, 4) as $card) {
            if (is_array($card) && in_array($card['type'] ?? '', ['table', 'kpi', 'breakdown'], true)) {
                $cards[] = $this->sanitizeSingleUiCard($card, $moduleRoutes);
            }
        }

        return $cards;
    }

    /**
     * @param array<string, mixed>  $card
     * @param array<string, string> $moduleRoutes
     * @return array<string, mixed>
     */
    private function sanitizeSingleUiCard(array $card, array $moduleRoutes): array
    {
        $rawMod = isset($card['module']) ? strtolower(preg_replace('/\W/', '', (string) $card['module']) ?? '') : '';
        $rawUrl = is_string($card['action_url'] ?? null) ? trim($card['action_url']) : '';
        $safeUrl = $this->resolveSafeCardActionUrl($rawUrl, $rawMod, $moduleRoutes);

        return [
            'type'       => (string) $card['type'],
            'title'      => strip_tags((string) ($card['title'] ?? '')),
            'value'      => isset($card['value']) ? strip_tags((string) $card['value']) : null,
            'subtitle'   => isset($card['subtitle']) ? strip_tags((string) $card['subtitle']) : null,
            'action_url' => $safeUrl,
            'module'     => $rawMod !== '' ? $rawMod : null,
            'columns'    => is_array($card['columns'] ?? null) ? array_map('strval', $card['columns']) : [],
            'rows'       => is_array($card['rows'] ?? null) ? $card['rows'] : [],
            'row_ids'    => is_array($card['row_ids'] ?? null) ? array_map('intval', $card['row_ids']) : [],
            'items'      => is_array($card['items'] ?? null) ? array_slice($card['items'], 0, 8) : [],
        ];
    }

    /** @param array<string, string> $moduleRoutes */
    private function resolveSafeCardActionUrl(string $rawUrl, string $cardMod, array $moduleRoutes): ?string
    {
        if ($rawUrl === '' || !str_starts_with($rawUrl, '/') || !$this->isSafeLinkTarget($rawUrl)) {
            return null;
        }
        [$pathPart, $queryPart] = array_pad(explode('?', explode('#', $rawUrl, 2)[0], 2), 2, '');
        if (preg_match('#^/(?:api|htmx)(?:/|$)#i', $pathPart) === 1) {
            return ($cardMod !== '' && isset($moduleRoutes[$cardMod])) ? $moduleRoutes[$cardMod] : null;
        }

        $tierPattern = implode('|', array_map(
            static fn(string $name): string => preg_quote($name, '#'),
            TierRegistry::names()
        ));
        $dePrefixed = $tierPattern !== ''
            ? (preg_replace("#^/(?:{$tierPattern})(?=/|$)#i", '', $pathPart) ?? $pathPart)
            : $pathPart;
        $cleanPath = $dePrefixed !== '' ? $dePrefixed : '/';
        if (preg_match('#^/([a-z0-9_]+)$#i', $cleanPath, $m) === 1) {
            $slug = strtolower($m[1]);
            if (isset($moduleRoutes[$slug])) {
                $cleanPath = $moduleRoutes[$slug];
            }
        }
        $candidate = $queryPart !== '' ? "{$cleanPath}?{$queryPart}" : $cleanPath;

        return $this->isSafeLinkTarget($candidate) ? $candidate : null;
    }

    private function isSafeLinkTarget(string $url): bool
    {
        if ($url === '' || str_starts_with($url, '//')) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return !str_contains($url, "\n") && !str_contains($url, "\r");
        }
        $parsed = SafeUriParser::parse($url);

        return $parsed !== null
            && in_array($parsed->scheme, ['http', 'https'], true)
            && $parsed->host !== null
            && $this->trustedDomainService->isHostTrusted($parsed->host);
    }
}
