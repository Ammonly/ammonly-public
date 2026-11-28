<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Strict declaration-level CSS inline style sanitizer using property and value allowlists.
 *
 * Eliminates denylist regex reassembly (e.g. `javajavascript:script:`), remote CSS image beacons
 * (`image-set()`, `-webkit-image-set()`, `cross-fade()`, `url()`), and UI-redressing overlays
 * (`position: fixed`, `z-index`, `inset`) across both Email HTML and SVG sanitization pipelines.
 *
 * @package App\Core\Security\Sanitizer
 */
final readonly class InlineStyleSanitizer
{
    /** @var list<string> Safe CSS presentation properties permitted in sanitized email HTML. */
    private const array EMAIL_ALLOWED_PROPERTIES = [
        'color', 'background', 'background-color', 'background-image', 'background-repeat',
        'background-position', 'background-size',
        'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant',
        'line-height', 'letter-spacing', 'word-spacing', 'text-align', 'text-align-last', 'text-decoration',
        'text-transform', 'text-indent', 'white-space', 'word-break', 'overflow-wrap', 'vertical-align',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'margin-inline', 'margin-inline-start', 'margin-inline-end',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'padding-inline', 'padding-inline-start', 'padding-inline-end',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-inline', 'border-inline-start', 'border-inline-end',
        'border-inline-color', 'border-inline-style', 'border-inline-width',
        'border-color', 'border-style', 'border-width', 'border-radius', 'border-collapse', 'border-spacing',
        'inset-inline', 'inset-inline-start', 'inset-inline-end',
        'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
        'display', 'box-sizing', 'opacity', 'list-style', 'list-style-type', 'table-layout',
        'direction', 'unicode-bidi',
    ];

    /** @var list<string> Safe CSS presentation properties permitted inside sanitized SVG `style` attributes. */
    private const array SVG_ALLOWED_PROPERTIES = [
        'fill', 'fill-opacity', 'fill-rule',
        'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin',
        'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'stroke-miterlimit',
        'opacity', 'stop-color', 'stop-opacity', 'color', 'visibility', 'display',
        'font-family', 'font-size', 'font-weight', 'font-style',
        'text-anchor', 'dominant-baseline', 'letter-spacing',
        'paint-order', 'vector-effect', 'shape-rendering',
    ];

    /** @var list<string> Safe `display` keyword values permitted in inline styles. */
    private const array ALLOWED_DISPLAY_VALUES = [
        'block', 'inline', 'inline-block', 'table', 'table-cell', 'table-row', 'flex', 'none',
    ];

    private const string SAFE_COLOR_FUNC_REGEX = '/^(?:rgba?|hsla?)\(\s*[\d.,\s%\/+-]+\s*\)$/i';
    private const string SAFE_REMOTE_URL_FUNC_REGEX = '/^url\(\s*(["\']?)(https?:\/\/[^\s"\'()\\\\<>]+)\1\s*\)$/i';
    private const string SAFE_DATA_URL_FUNC_REGEX =
        '/^url\(\s*(["\']?)(data:image\/(?:png|jpeg|gif|webp);base64,[a-z0-9+\/=]+)\1\s*\)$/i';
    private const string SAFE_PLAIN_VALUE_REGEX = '/^[a-zA-Z0-9\p{L}\s#%.,+\-\'"\/!]+$/u';

    /**
     * Sanitizes an inline email CSS `style` attribute value via strict property/value allowlists.
     */
    public static function sanitizeEmailStyle(string $style, bool $allowRemoteUrls): ?string
    {
        $sanitized = self::sanitizeDeclarations($style, self::EMAIL_ALLOWED_PROPERTIES, $allowRemoteUrls);

        return $sanitized !== '' ? $sanitized : null;
    }

    /**
     * Sanitizes an inline SVG CSS `style` attribute value via strict SVG property/value allowlists.
     */
    public static function sanitizeSvgStyle(string $style): string
    {
        return self::sanitizeDeclarations($style, self::SVG_ALLOWED_PROPERTIES, false);
    }

    /**
     * Splits CSS declarations on `;` while ignoring semicolons inside `url(...)` parentheses or quotes
     * (preserving `data:image/png;base64,...` embedded raster assets).
     *
     * @return list<string>
     */
    public static function splitDeclarations(string $style): array
    {
        $parts = [];
        $buf = '';
        $parenDepth = 0;
        $quote = '';
        $len = strlen($style);

        for ($i = 0; $i < $len; $i++) {
            $ch = $style[$i];
            if ($quote !== '') {
                $buf .= $ch;
                if ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
            } elseif ($ch === '(') {
                $parenDepth++;
            } elseif ($ch === ')' && $parenDepth > 0) {
                $parenDepth--;
            } elseif ($ch === ';' && $parenDepth === 0) {
                $parts[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }
        if (trim($buf) !== '') {
            $parts[] = $buf;
        }

        return $parts;
    }

    /**
     * @param list<string> $allowedProperties
     */
    private static function sanitizeDeclarations(string $style, array $allowedProperties, bool $allowRemoteUrls): string
    {
        if (self::containsForbiddenGlobalSyntax($style)) {
            return '';
        }

        $safeDeclarations = [];
        foreach (self::splitDeclarations($style) as $rawDeclaration) {
            $trimmed = trim($rawDeclaration);
            if ($trimmed === '' || !str_contains($trimmed, ':')) {
                continue;
            }

            [$rawProperty, $rawValue] = explode(':', $trimmed, 2);
            $property = strtolower(trim($rawProperty));
            $value = trim($rawValue);

            if (
                $value === ''
                || preg_match('/^[a-z][a-z0-9-]*$/', $property) !== 1
                || !in_array($property, $allowedProperties, true)
            ) {
                continue;
            }

            $cleanValue = self::validateDeclarationValue($property, $value, $allowRemoteUrls);
            if ($cleanValue !== null) {
                $safeDeclarations[] = $property . ': ' . $cleanValue;
            }
        }

        return implode('; ', $safeDeclarations);
    }

    private static function containsForbiddenGlobalSyntax(string $style): bool
    {
        return str_contains($style, '\\')
            || str_contains($style, '/*')
            || str_contains($style, '*/')
            || str_contains($style, '<!--')
            || str_contains($style, '-->')
            || str_contains($style, '{')
            || str_contains($style, '}')
            || preg_match('/[\x00-\x1F\x7F]/', $style) === 1;
    }

    private static function validateDeclarationValue(string $property, string $value, bool $allowRemoteUrls): ?string
    {
        if ($property === 'display') {
            $lower = strtolower($value);

            return in_array($lower, self::ALLOWED_DISPLAY_VALUES, true) ? $lower : null;
        }

        if (str_contains($value, '(') || str_contains($value, ')')) {
            return self::validateFunctionalValue($property, $value, $allowRemoteUrls);
        }

        $hasUnsafeChar = str_contains($value, ':')
            || str_contains($value, '@')
            || str_contains($value, '<')
            || str_contains($value, '>');

        return (!$hasUnsafeChar && preg_match(self::SAFE_PLAIN_VALUE_REGEX, $value) === 1) ? $value : null;
    }

    private static function validateFunctionalValue(string $property, string $value, bool $allowRemoteUrls): ?string
    {
        if (preg_match(self::SAFE_COLOR_FUNC_REGEX, $value) === 1) {
            return $value;
        }

        $isBackground = $property === 'background' || $property === 'background-image';
        $resolvedUrl = null;
        if ($isBackground && preg_match(self::SAFE_DATA_URL_FUNC_REGEX, $value, $dataMatch) === 1) {
            $resolvedUrl = $dataMatch[2];
        } elseif (
            $allowRemoteUrls
            && $isBackground
            && preg_match(self::SAFE_REMOTE_URL_FUNC_REGEX, $value, $matches) === 1
        ) {
            $resolvedUrl = $matches[2];
        }

        return $resolvedUrl !== null ? sprintf('url("%s")', $resolvedUrl) : null;
    }
}
