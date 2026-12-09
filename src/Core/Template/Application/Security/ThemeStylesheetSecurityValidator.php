<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Importer\TemplatePackageImportException;

/**
 * CSS Level 3 lexical security validator for imported, cloned, and custom Storefront theme stylesheets.
 */
final readonly class ThemeStylesheetSecurityValidator
{
    private const string REPLACEMENT_CHAR = "\u{FFFD}";
    private const string SAFE_FRAG_RX = '/^#[a-zA-Z0-9_-]{1,128}$/';
    private const string SAFE_DATA_IMAGE_RX = '/^data:image\/(?:png|jpeg|gif|webp);base64,[a-zA-Z0-9+\/=]+$/i';
    private const string SAFE_REL_PATH_RX = '/^[a-zA-Z0-9_.\/-]+(?:\?[a-zA-Z0-9_=&.%-]+)?(?:#[a-zA-Z0-9_.-]+)?$/';
    private const string DISALLOWED_HTML_RX = '/(?:<!--|-->|<\s*\/?\s*(?:style|script)\b)/i';
    private const string DESCRIPTOR_RX = '/^(?:\d+(?:\.\d+)?(?:x|dpi|dppx|dpcm)|type\([^)]*\))$/i';
    private const array PUNCTUATION = ['(', ')', '{', '}', ';', ':', ','];

    public static function assertSafeStylesheet(string $rawCss, string $sourceLabel = 'theme.css'): void
    {
        if (!self::isSafeStylesheet($rawCss)) {
            throw new TemplatePackageImportException(
                'External or unsafe CSS URL/directive rejected in ' . $sourceLabel,
                422
            );
        }
    }

    public static function isSafeStylesheet(string $rawCss): bool
    {
        if (trim($rawCss) === '') {
            return true;
        }
        if (str_contains($rawCss, "\0") || preg_match(self::DISALLOWED_HTML_RX, $rawCss) === 1) {
            return false;
        }
        $tokens = self::tokenize($rawCss);

        return $tokens !== null && self::validateTokenStream($tokens);
    }

    /** @return list<array{type: string, value: string}>|null */
    private static function tokenize(string $css): ?array
    {
        $tokens = [];
        $len = strlen($css);
        $i = 0;

        while ($i < $len) {
            if (self::skipWhitespaceOrComment($css, $len, $i)) {
                continue;
            }
            $ch = $css[$i];
            if ($ch === '"' || $ch === "'") {
                $strTok = self::consumeQuotedString($css, $len, $i);
                if ($strTok === null) {
                    return null;
                }
                $tokens[] = ['type' => 'string', 'value' => $strTok];
                continue;
            }
            if (in_array($ch, self::PUNCTUATION, true)) {
                $tokens[] = ['type' => 'punct', 'value' => $ch];
                $i++;
                continue;
            }
            $tokens[] = self::consumeWordOrAtToken($css, $len, $i);
        }

        return $tokens;
    }

    private static function skipWhitespaceOrComment(string $css, int $len, int &$i): bool
    {
        if (ctype_space($css[$i])) {
            $i++;
            return true;
        }
        if ($css[$i] === '/' && ($i + 1) < $len && $css[$i + 1] === '*') {
            $end = strpos($css, '*/', $i + 2);
            $i = $end === false ? $len : ($end + 2);
            return true;
        }

        return false;
    }

    private static function consumeQuotedString(string $css, int $len, int &$i): ?string
    {
        $quote = $css[$i++];
        $buf = '';
        while ($i < $len) {
            $ch = $css[$i];
            if ($ch === '\\') {
                $buf .= self::consumeStringEscape($css, $len, $i);
                continue;
            }
            if ($ch === $quote) {
                $i++;
                return $buf;
            }
            if ($ch === "\n" || $ch === "\r") {
                return null;
            }
            $buf .= $ch;
            $i++;
        }

        return null;
    }

    private static function consumeStringEscape(string $css, int $len, int &$i): string
    {
        $next = $css[$i + 1] ?? '';
        if ($next === "\n" || $next === "\f") {
            $i += 2;
            return '';
        }
        if ($next === "\r") {
            $i += (($i + 2) < $len && $css[$i + 2] === "\n") ? 3 : 2;
            return '';
        }

        return self::consumeCssEscape($css, $len, $i);
    }

    /** @return array{type: string, value: string} */
    private static function consumeWordOrAtToken(string $css, int $len, int &$i): array
    {
        $isAt = $css[$i] === '@';
        if ($isAt) {
            $i++;
        }
        $buf = '';
        while ($i < $len) {
            $ch = $css[$i];
            if ($ch === '/' && ($i + 1) < $len && $css[$i + 1] === '*') {
                $end = strpos($css, '*/', $i + 2);
                $i = $end === false ? $len : ($end + 2);
                continue;
            }
            if ($ch === '\\') {
                $buf .= self::consumeCssEscape($css, $len, $i);
                continue;
            }
            if (ctype_space($ch) || $ch === '"' || $ch === "'" || in_array($ch, self::PUNCTUATION, true)) {
                break;
            }
            $buf .= $ch;
            $i++;
        }

        return ['type' => $isAt ? 'at' : 'ident', 'value' => $buf];
    }

    private static function consumeCssEscape(string $css, int $len, int &$i): string
    {
        $i++;
        if ($i >= $len) {
            return self::REPLACEMENT_CHAR;
        }
        $hex = '';
        while ($i < $len && strlen($hex) < 6 && ctype_xdigit($css[$i])) {
            $hex .= $css[$i++];
        }
        if ($hex === '') {
            return $css[$i++];
        }
        self::skipOptionalEscapeWhitespace($css, $len, $i);
        $cp = (int) hexdec($hex);
        $isInvalidCodepoint = $cp <= 0 || ($cp >= 0xD800 && $cp <= 0xDFFF) || $cp > 0x10FFFF;
        $decoded = $isInvalidCodepoint ? false : mb_chr($cp, 'UTF-8');

        return $decoded !== false ? $decoded : self::REPLACEMENT_CHAR;
    }

    private static function skipOptionalEscapeWhitespace(string $css, int $len, int &$i): void
    {
        if ($i >= $len || !in_array($css[$i], ["\r", "\n", "\t", ' ', "\f"], true)) {
            return;
        }
        if ($css[$i] === "\r" && ($i + 1) < $len && $css[$i + 1] === "\n") {
            $i++;
        }
        $i++;
    }

    /** @param list<array{type: string, value: string}> $tokens */
    private static function validateTokenStream(array $tokens): bool
    {
        $count = count($tokens);
        $i = 0;

        while ($i < $count) {
            $tok = $tokens[$i];
            $lower = strtolower($tok['value']);

            if ($tok['type'] === 'at' && !self::validateAtRule($lower, $tokens, $count, $i)) {
                return false;
            }
            if ($tok['type'] === 'ident' && !self::validateIdentOrFunction($lower, $tokens, $count, $i)) {
                return false;
            }
            $i++;
        }

        return true;
    }

    /** @param list<array{type: string, value: string}> $tokens */
    private static function validateAtRule(string $atName, array $tokens, int $count, int &$i): bool
    {
        if ($atName === 'namespace') {
            return false;
        }
        if ($atName !== 'import') {
            return true;
        }

        $i++;
        $next = $tokens[$i] ?? null;
        $target = null;
        if ($next !== null && $next['type'] === 'string') {
            $target = $next['value'];
        } elseif ($next !== null && $next['type'] === 'ident' && strtolower($next['value']) === 'url') {
            $args = self::extractFunctionArgs($tokens, $count, $i);
            $target = ($args !== null && count($args) === 1) ? $args[0] : null;
        }

        return $target !== null && self::isSafeRelativeAssetUrl($target, true);
    }

    /** @param list<array{type: string, value: string}> $tokens */
    private static function validateIdentOrFunction(string $lower, array $tokens, int $count, int &$i): bool
    {
        $next = $tokens[$i + 1] ?? null;
        $isLegacyBinding = in_array($lower, ['-moz-binding', 'behavior'], true)
            && $next !== null
            && $next['type'] === 'punct'
            && $next['value'] === ':';
        if ($isLegacyBinding) {
            return false;
        }
        if ($next === null || $next['type'] !== 'punct' || $next['value'] !== '(') {
            return true;
        }

        return self::validateFunctionCall($lower, $tokens, $count, $i);
    }

    /** @param list<array{type: string, value: string}> $tokens */
    private static function validateFunctionCall(string $lower, array $tokens, int $count, int &$i): bool
    {
        if ($lower === 'expression') {
            return false;
        }
        if ($lower === 'url' || $lower === 'src') {
            $args = self::extractFunctionArgs($tokens, $count, $i);
            return $args !== null && $args !== [] && self::isSafeCssUrlCandidate(implode('', $args));
        }

        return ($lower !== 'image-set' && $lower !== '-webkit-image-set')
            || self::validateImageSetFunction($tokens, $count, $i);
    }

    /** @param list<array{type: string, value: string}> $tokens @return list<string>|null */
    private static function extractFunctionArgs(array $tokens, int $count, int &$i): ?array
    {
        if (($tokens[$i + 1]['value'] ?? '') !== '(') {
            return null;
        }
        $i += 2;
        $depth = 1;
        $parts = [];
        while ($i < $count) {
            $tok = $tokens[$i];
            if ($tok['type'] === 'punct' && $tok['value'] === '(') {
                $depth++;
            } elseif ($tok['type'] === 'punct' && $tok['value'] === ')' && --$depth === 0) {
                return $parts;
            }
            $parts[] = $tok['value'];
            $i++;
        }

        return null;
    }

    /** @param list<array{type: string, value: string}> $tokens */
    private static function validateImageSetFunction(array $tokens, int $count, int &$i): bool
    {
        $i += 2;
        $depth = 1;
        $hasCandidate = false;
        $valid = true;

        while ($i < $count && $valid) {
            $tok = $tokens[$i];
            if ($tok['type'] === 'punct' && $tok['value'] === '(') {
                $depth++;
            } elseif ($tok['type'] === 'punct' && $tok['value'] === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } else {
                $valid = self::validateImageSetToken($tok, $tokens, $count, $i, $hasCandidate);
            }
            $i++;
        }

        return $valid && $depth === 0 && $hasCandidate;
    }

    /** @param array{type: string, value: string} $tok @param list<array{type: string, value: string}> $tokens */
    private static function validateImageSetToken(
        array $tok, array $tokens, int $count, int &$i, bool &$hasCandidate,
    ): bool {
        if ($tok['type'] === 'string') {
            $hasCandidate = true;
            return self::isSafeCssUrlCandidate($tok['value']);
        }
        if ($tok['type'] !== 'ident') {
            return true;
        }
        $lower = strtolower($tok['value']);
        $isUrlFn = $lower === 'url' || $lower === 'src';
        if ($isUrlFn) {
            $args = self::extractFunctionArgs($tokens, $count, $i);
            $hasCandidate = true;
        }

        return $isUrlFn
            ? ($args !== null && $args !== [] && self::isSafeCssUrlCandidate(implode('', $args)))
            : (preg_match(self::DESCRIPTOR_RX, $tok['value']) === 1);
    }

    private static function isSafeCssUrlCandidate(string $rawUrl): bool
    {
        $compact = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $rawUrl);
        if ($compact === '' || preg_match(self::SAFE_FRAG_RX, $compact) === 1) {
            return true;
        }
        if (str_starts_with(strtolower($compact), 'data:')) {
            return preg_match(self::SAFE_DATA_IMAGE_RX, $compact) === 1;
        }

        return self::isSafeRelativeAssetUrl($compact, false);
    }

    private static function isSafeRelativeAssetUrl(string $rawUrl, bool $requireCssExtension): bool
    {
        $compact = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $rawUrl);
        $hasUnsafeSyntax = $compact === ''
            || str_starts_with($compact, '//')
            || str_contains($compact, ':')
            || str_contains($compact, '\\')
            || preg_match(self::SAFE_REL_PATH_RX, $compact) !== 1;
        if ($hasUnsafeSyntax) {
            return false;
        }

        $pathOnly = (string) strtok($compact, '?#');
        if ($requireCssExtension && !str_ends_with(strtolower($pathOnly), '.css')) {
            return false;
        }

        return str_starts_with($pathOnly, '/')
            ? !str_contains($pathOnly, '..')
            : self::isWithinRelativeDepthBound($pathOnly);
    }

    private static function isWithinRelativeDepthBound(string $pathOnly): bool
    {
        $depth = 0;
        foreach (explode('/', $pathOnly) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            $depth += $seg === '..' ? -1 : 1;
            if ($depth < -1) {
                return false;
            }
        }

        return true;
    }
}
