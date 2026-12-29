<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\BlockCompiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Application\Service\DefaultCurrencyResolver;

/**
 * Centralized security sanitizer for document template block compilers.
 *
 * Enforces strict identifier, dotted-path, CSS value, currency, URL, and Twig-literal
 * allowlists to prevent Twig SSTI, `#{...}` string interpolation, and Chromium PDF CSS SSRF.
 */
final readonly class TemplateBlockSanitizer
{
    private const string IDENTIFIER_RX = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';
    private const string DOTTED_IDENTIFIER_RX = '/^[a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*$/';
    private const string CSS_COLOR_RX = '/^#[0-9a-fA-F]{3,8}$/';
    private const string CSS_LENGTH_RX = '/^\d+(?:\.\d{1,2})?(?:px|pt|%|em|rem|mm|cm)$/';
    private const string CURRENCY_RX = '/^[A-Za-z0-9$€£¥₹]{1,8}$/u';
    private const string SIMPLE_TWIG_VAR_RX = '/^\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*(?:\.[a-zA-Z_][a-zA-Z0-9_]*)*)\s*\}\}$/';

    private const string DEFAULT_APP_URL_TOKEN = '{{ system.app_url }}';

    private const array ALLOWED_ALIGNS = ['left', 'center', 'right', 'justify'];
    private const array ALLOWED_FONT_WEIGHTS = [
        'normal', 'bold', 'semibold', 'lighter', 'bolder',
        '100', '200', '300', '400', '500', '600', '700', '800', '900',
    ];
    private const array ALLOWED_TEXT_TRANSFORMS = ['none', 'uppercase', 'lowercase', 'capitalize'];
    private const array ALLOWED_SPARKLINE_TYPES = ['bar', 'line'];

    public static function sanitizeIdentifier(string $raw, string $fallback): string
    {
        $trimmed = trim($raw);

        return preg_match(self::IDENTIFIER_RX, $trimmed) === 1 ? $trimmed : $fallback;
    }

    public static function sanitizeDottedIdentifier(string $raw, string $fallback): string
    {
        $trimmed = trim($raw);

        return preg_match(self::DOTTED_IDENTIFIER_RX, $trimmed) === 1 ? $trimmed : $fallback;
    }

    public static function sanitizeCurrency(string $raw, string $fallback = ''): string
    {
        $trimmed = trim($raw);
        if ($trimmed !== '' && preg_match(self::CURRENCY_RX, $trimmed) === 1) {
            return $trimmed;
        }
        $candidate = trim($fallback) !== ''
            ? trim($fallback)
            : DefaultCurrencyResolver::resolveBootstrapDefault('');

        return ($candidate !== '' && preg_match(self::CURRENCY_RX, $candidate) === 1) ? $candidate : '';
    }

    public static function sanitizeSparklineType(string $raw, string $fallback = 'bar'): string
    {
        $lower = strtolower(trim($raw));

        return in_array($lower, self::ALLOWED_SPARKLINE_TYPES, true) ? $lower : $fallback;
    }

    /**
     * Produces a single-quoted Twig string literal (Twig never evaluates `#{...}` inside single quotes).
     */
    public static function twigStringLiteral(string $value): string
    {
        $clean = str_replace(["\0", "\r", "\n"], ['', '', ' '], $value);
        $escaped = str_replace(['\\', "'"], ['\\\\', "\\'"], $clean);

        return "'" . $escaped . "'";
    }

    /**
     * Escapes HTML entities and neutralizes literal Twig delimiters in static block text/labels.
     */
    public static function escapeStaticText(string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return str_replace(['{', '}'], ['&#123;', '&#125;'], $escaped);
    }

    public static function sanitizeCssAlign(string $raw, string $fallback = 'left'): string
    {
        $lower = strtolower(trim($raw));

        return in_array($lower, self::ALLOWED_ALIGNS, true) ? $lower : $fallback;
    }

    public static function sanitizeCssFontWeight(string $raw, string $fallback = 'normal'): string
    {
        $lower = strtolower(trim($raw));

        return in_array($lower, self::ALLOWED_FONT_WEIGHTS, true) ? $lower : $fallback;
    }

    public static function sanitizeCssTextTransform(string $raw, string $fallback = 'none'): string
    {
        $lower = strtolower(trim($raw));

        return in_array($lower, self::ALLOWED_TEXT_TRANSFORMS, true) ? $lower : $fallback;
    }

    public static function sanitizeCssColor(string $raw, string $fallback = '#1e293b'): string
    {
        $trimmed = trim($raw);

        return preg_match(self::CSS_COLOR_RX, $trimmed) === 1 ? $trimmed : $fallback;
    }

    public static function sanitizeCssLength(string $raw, string $fallback = 'auto', bool $allowAuto = true): string
    {
        $trimmed = strtolower(trim($raw));
        if ($allowAuto && $trimmed === 'auto') {
            return 'auto';
        }

        return preg_match(self::CSS_LENGTH_RX, $trimmed) === 1 ? $trimmed : $fallback;
    }

    /**
     * Restricts CTA URLs strictly to `https://`, `http://`, `mailto:`, safe relative `/...`,
     * or the canonical default `{{ system.app_url }}` expression.
     */
    public static function sanitizeCtaUrl(?string $raw): string
    {
        if ($raw === null || trim($raw) === self::DEFAULT_APP_URL_TOKEN) {
            return self::DEFAULT_APP_URL_TOKEN;
        }

        $trimmed = trim($raw);
        $hasForbiddenChars = $trimmed === ''
            || preg_match('/[\x00-\x20\x7F]/', $trimmed) === 1
            || str_contains($trimmed, '{{')
            || str_contains($trimmed, '{%')
            || str_contains($trimmed, '{#');
        if ($hasForbiddenChars) {
            return '#';
        }

        $lower = strtolower($trimmed);
        $isHttp = str_starts_with($lower, 'https://') || str_starts_with($lower, 'http://');
        $isMailto = str_starts_with($lower, 'mailto:') && !preg_match('/[<>"\']/', $trimmed);
        $isSafeRel = str_starts_with($trimmed, '/')
            && !str_starts_with($trimmed, '//')
            && !str_contains($trimmed, '..')
            && !str_contains($trimmed, '\\');

        return ($isHttp || $isMailto || $isSafeRel)
            ? htmlspecialchars($trimmed, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            : '#';
    }

    /**
     * Resolves a bank-transfer QR parameter to either a safe Twig expression (default or validated
     * `{{ var.path }}` binding) or a single-quoted literal string.
     */
    public static function resolveTwigArgOrDefault(mixed $rawValue, string $defaultTwigExpr): string
    {
        if (!is_string($rawValue) || trim($rawValue) === '') {
            return $defaultTwigExpr;
        }

        $trimmed = trim($rawValue);
        if (preg_match(self::SIMPLE_TWIG_VAR_RX, $trimmed, $m) === 1) {
            return $m[1] . "|default('')";
        }

        return self::twigStringLiteral($trimmed);
    }
}
