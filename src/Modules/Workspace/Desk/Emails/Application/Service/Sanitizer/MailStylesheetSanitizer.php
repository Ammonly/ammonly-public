<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Deterministic CSS `<style>` and `@media` sanitizer for isolated Webmail `srcdoc` rendering.
 *
 * Preserves responsive multi-column newsletter layouts (`@media (max-width: ...)`, class/table
 * rules) inside `<iframe sandbox="allow-popups">` while neutralizing `@import`, `@font-face`
 * tracking beacons, CSS backslash escapes, legacy script expressions, fixed viewport overlays,
 * `<style>` tag breakouts, and unauthorized external `url()` / `image-set()` requests.
 */
final readonly class MailStylesheetSanitizer
{
    private const int MAX_STYLESHEET_BYTES = 131072;
    private const int MAX_RULE_BLOCKS = 400;

    private const string FORBIDDEN_RULE_TOKENS_REGEX =
        '/(?:@import|@charset|@namespace|@layer|@font-face|expression\s*\(|behavior\s*:|'
        . '-moz-binding|javascript\s*:|vbscript\s*:|\bcontent\s*:|\bpointer-events\s*:|\bfilter\s*:)/i';

    private const string SAFE_MEDIA_QUERY_REGEX =
        '/^@media\s+[a-z0-9\s(),:\-\/.]+$/i';

    private const string SAFE_SELECTOR_LIST_REGEX =
        '/^[a-zA-Z0-9_\-#.*,>+~\s:\[\]="\'()]+$/';

    private const string SAFE_DATA_IMAGE_REGEX =
        '#^data:image/(?:png|jpeg|gif|webp);base64,[a-z0-9+/=]+$#i';

    /**
     * Extracts all `<style>` blocks from raw HTML and returns sanitized CSS rules.
     *
     * @return array{css: string, hasBlockedImages: bool}
     */
    public function extractAndSanitize(string $rawHtml, bool $allowRemoteImages = false): array
    {
        if ($rawHtml === '' || stripos($rawHtml, '<style') === false) {
            return ['css' => '', 'hasBlockedImages' => false];
        }

        if (!preg_match_all('#<style\b[^>]*>(.*?)</style>#is', $rawHtml, $matches)) {
            return ['css' => '', 'hasBlockedImages' => false];
        }

        $hasBlockedImages = false;
        $chunks = [];
        foreach ($matches[1] as $rawCss) {
            $clean = $this->sanitizeStylesheet((string) $rawCss, $allowRemoteImages, $hasBlockedImages, 0);
            if ($clean !== '') {
                $chunks[] = $clean;
            }
        }

        return [
            'css'              => implode("\n", $chunks),
            'hasBlockedImages' => $hasBlockedImages,
        ];
    }

    /**
     * Sanitizes a raw CSS stylesheet string (supporting 1 level of `@media` nesting).
     */
    public function sanitizeStylesheet(
        string $rawCss,
        bool $allowRemoteImages,
        bool &$hasBlockedImages,
        int $depth = 0,
    ): string {
        $boundedCss = strlen($rawCss) > self::MAX_STYLESHEET_BYTES
            ? substr($rawCss, 0, self::MAX_STYLESHEET_BYTES)
            : $rawCss;
        $cleaned = $this->stripCommentsAndControlChars($boundedCss);
        if ($cleaned === '') {
            return '';
        }

        $blocks = array_slice($this->splitTopLevelBlocks($cleaned), 0, self::MAX_RULE_BLOCKS);
        $safeBlocks = [];

        foreach ($blocks as $block) {
            $rendered = $this->sanitizeBlock(
                $block['prelude'],
                $block['body'],
                $allowRemoteImages,
                $hasBlockedImages,
                $depth
            );
            if ($rendered !== '') {
                $safeBlocks[] = $rendered;
            }
        }

        return implode("\n", $safeBlocks);
    }

    private function stripCommentsAndControlChars(string $rawCss): string
    {
        $withoutComments = (string) preg_replace('#/\*.*?\*/#s', '', $rawCss);
        $withoutHtmlWrappers = str_replace(['<!--', '-->'], '', $withoutComments);
        $withoutTags = (string) preg_replace('#</?style\b[^>]*>#i', '', $withoutHtmlWrappers);

        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $withoutTags));
    }

    /**
     * Splits stylesheet text into balanced `{ ... }` blocks while ignoring stray `@import ...;` statements.
     *
     * @return list<array{prelude: string, body: string}>
     */
    private function splitTopLevelBlocks(string $css): array
    {
        $blocks = [];
        $len = strlen($css);
        $cursor = 0;
        $openChar = chr(123);

        while ($cursor < $len) {
            $openBrace = strpos($css, $openChar, $cursor);
            if ($openBrace === false) {
                break;
            }

            $prelude = trim(substr($css, $cursor, $openBrace - $cursor));
            if (str_contains($prelude, ';')) {
                $parts = explode(';', $prelude);
                $prelude = trim((string) array_last($parts));
            }

            $closeBrace = $this->findMatchingBrace($css, $openBrace, $len);
            if ($closeBrace === null) {
                break;
            }

            $body = substr($css, $openBrace + 1, $closeBrace - $openBrace - 1);
            $blocks[] = ['prelude' => $prelude, 'body' => $body];
            $cursor = $closeBrace + 1;
        }

        return $blocks;
    }

    private function findMatchingBrace(string $css, int $openPos, int $len): ?int
    {
        $depth = 0;
        $quote = '';

        for ($i = $openPos; $i < $len; $i++) {
            $ch = $css[$i];
            if ($quote !== '') {
                $quote = $this->consumeQuotedState($css, $i, $quote);
                continue;
            }
            $code = ord($ch);
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
            } elseif ($code === 123) {
                $depth++;
            } elseif ($code === 125 && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    private function consumeQuotedState(string $css, int $idx, string $quote): string
    {
        return ($css[$idx] === $quote && ($idx === 0 || $css[$idx - 1] !== '\\')) ? '' : $quote;
    }

    private function sanitizeBlock(
        string $prelude,
        string $body,
        bool $allowRemoteImages,
        bool &$hasBlockedImages,
        int $depth,
    ): string {
        $hasBadToken = $prelude === ''
            || str_contains($prelude, '\\')
            || str_contains($prelude, '<')
            || preg_match(self::FORBIDDEN_RULE_TOKENS_REGEX, $prelude) === 1;
        if ($hasBadToken) {
            return '';
        }

        if (str_starts_with(strtolower($prelude), '@')) {
            return $this->sanitizeMediaBlock($prelude, $body, $allowRemoteImages, $hasBlockedImages, $depth);
        }

        $cleanDecls = $this->isSafeSelectorList($prelude)
            ? $this->sanitizeDeclarations($body, $allowRemoteImages, $hasBlockedImages)
            : '';

        return $cleanDecls !== '' ? ($prelude . ' ' . chr(123) . ' ' . $cleanDecls . ' ' . chr(125)) : '';
    }

    private function sanitizeMediaBlock(
        string $prelude,
        string $body,
        bool $allowRemoteImages,
        bool &$hasBlockedImages,
        int $depth,
    ): string {
        if ($depth >= 1 || preg_match(self::SAFE_MEDIA_QUERY_REGEX, $prelude) !== 1) {
            return '';
        }

        $inner = $this->sanitizeStylesheet($body, $allowRemoteImages, $hasBlockedImages, $depth + 1);
        return $inner !== '' ? sprintf("%s {\n%s\n}", $prelude, $inner) : '';
    }

    private function isSafeSelectorList(string $selectorList): bool
    {
        if (preg_match(self::SAFE_SELECTOR_LIST_REGEX, $selectorList) !== 1) {
            return false;
        }

        return preg_match('/(?::root|\bhtml\b|\bbody\b|::?before\b|::?after\b|@)/i', $selectorList) !== 1;
    }

    private function sanitizeDeclarations(string $body, bool $allowRemoteImages, bool &$hasBlockedImages): string
    {
        $safe = [];
        foreach (\App\Core\Security\Sanitizer\InlineStyleSanitizer::splitDeclarations($body) as $rawDecl) {
            $decl = trim($rawDecl);
            $clean = $this->sanitizeSingleDeclaration($decl, $allowRemoteImages, $hasBlockedImages);
            if ($clean !== '') {
                $safe[] = $clean;
            }
        }

        return implode('; ', $safe);
    }

    private function sanitizeSingleDeclaration(string $decl, bool $allowRemoteImages, bool &$hasBlockedImages): string
    {
        if (
            $decl === ''
            || !str_contains($decl, ':')
            || str_contains($decl, '\\')
            || str_contains($decl, '<')
            || str_contains($decl, '>')
            || preg_match(self::FORBIDDEN_RULE_TOKENS_REGEX, $decl) === 1
        ) {
            return '';
        }

        if (preg_match('/(?:-webkit-)?image-set\s*\(/i', $decl) === 1) {
            $remoteRx = '/(?:https?:|\/\/|\b(?!cid:|data:)[a-z][a-z0-9+.-]*:)/i';
            if (!$allowRemoteImages && preg_match($remoteRx, $decl) === 1) {
                $hasBlockedImages = true;
            }
            $decl = (string) preg_replace('/(?:-webkit-)?image-set\s*\([^;]*\)/i', 'none', $decl);
        }

        $decl = $this->sanitizeDeclarationUrls($decl, $allowRemoteImages, $hasBlockedImages);
        $decl = (string) preg_replace('/position\s*:\s*(?:fixed|sticky|absolute)/i', 'position: relative', $decl);

        return (string) preg_replace('/z-index\s*:\s*(?:\d{3,}|[0-9.]+e[+-]?\d+)/i', 'z-index: 1', $decl);
    }

    private function sanitizeDeclarationUrls(string $decl, bool $allowRemoteImages, bool &$hasBlockedImages): string
    {
        return (string) preg_replace_callback(
            '/url\s*\(\s*(["\']?)(.*?)\1\s*\)/i',
            function (array $m) use ($allowRemoteImages, &$hasBlockedImages): string {
                return $this->resolveCssUrlToken($m[2], $allowRemoteImages, $hasBlockedImages);
            },
            $decl
        );
    }

    private function resolveCssUrlToken(string $rawTarget, bool $allowRemoteImages, bool &$hasBlockedImages): string
    {
        $rawUrl = trim((string) preg_replace('/\s+/', '', $rawTarget));
        if ($rawUrl === '' || str_contains($rawUrl, '\\')) {
            return 'none';
        }

        $isEmbedded = preg_match(self::SAFE_DATA_IMAGE_REGEX, $rawUrl) === 1
            || str_starts_with(strtolower($rawUrl), 'cid:');
        $isRemote = !$isEmbedded && (
            str_starts_with($rawUrl, '//')
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $rawUrl) === 1
        );
        if ($isRemote && !$allowRemoteImages) {
            $hasBlockedImages = true;
            return 'none';
        }
        $isAllowedRemote = $isRemote && preg_match('/^(?:https?:|\/\/)/i', $rawUrl) === 1;

        return ($isEmbedded || ($allowRemoteImages && $isAllowedRemote))
            ? 'url("' . str_replace(['"', "'", '(', ')'], '', $rawUrl) . '")'
            : 'none';
    }
}
