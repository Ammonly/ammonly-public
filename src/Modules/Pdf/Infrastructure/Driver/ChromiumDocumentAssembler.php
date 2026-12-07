<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Infrastructure\Driver;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Pdf\Infrastructure\Repository\SqlPdfMetadataLookupRepository;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Assembles HTML documents with W3C CSS Paged Media print layouts for Chromium.
 */
final readonly class ChromiumDocumentAssembler
{
    private const array ALLOWED_PAGE_FORMATS = [
        'a4'     => 'A4',
        'a3'     => 'A3',
        'a5'     => 'A5',
        'letter' => 'Letter',
        'legal'  => 'Legal',
    ];

    private const array ALLOWED_ORIENTATIONS = [
        'portrait'  => 'portrait',
        'landscape' => 'landscape',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_TAGS = [
        'script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'meta', 'base', 'link', 'svg', 'math', 'form', 'input', 'button',
        'select', 'textarea', 'audio', 'video', 'source', 'track', 'portal',
        'noscript', 'template',
    ];

    /** @var list<string> */
    private const array URI_ATTRIBUTES = [
        'src', 'href', 'action', 'data', 'poster', 'background',
        'cite', 'longdesc', 'ping', 'usemap', 'dynsrc', 'lowsrc', 'srcset',
    ];

    /**
     * Wraps raw HTML with modern HTML5 doctype, metadata, CSS Paged Media, and watermark.
     *
     * @param array<string, mixed> $options
     */
    public function assembleHtmlDocument(string $html, array $options): string
    {
        $defaults = SqlPdfMetadataLookupRepository::loadDefaults();
        $source = PdfSourceDocumentMeta::fromHtml($html);
        $rawLang = PdfSourceDocumentMeta::firstFilled(
            $options['language_code'] ?? null,
            $options['lang'] ?? null,
            $source['lang'],
            $defaults['default_lang'] ?? null
        ) ?? 'en';
        $safeLang = preg_match('/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})?$/', $rawLang) === 1
            ? strtolower($rawLang)
            : 'en';
        $rawTitle = PdfSourceDocumentMeta::firstFilled($options['title'] ?? null, $source['title']) ?? 'Document';
        $title = htmlspecialchars($rawTitle, ENT_QUOTES, 'UTF-8');
        $printCss = $this->buildPrintCss($options);
        $watermark = $this->buildWatermarkHtml((string) ($options['watermark_text'] ?? ''));
        $header = $this->sanitizeDocumentHtml($this->buildRunningHeader((string) ($options['header_html'] ?? '')));
        $footer = $this->sanitizeDocumentHtml($this->buildRunningFooter((string) ($options['footer_html'] ?? '')));
        $sanitizedContent = $this->sanitizeDocumentHtml($this->sanitizeMacroPlaceholders($html));

        return <<<HTML
<!DOCTYPE html>
<html lang="{$safeLang}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$title}</title>
    <style>
{$printCss}
    </style>
</head>
<body>
    {$watermark}
    {$header}
    <main class="pdf-document-body">
        {$sanitizedContent}
    </main>
    {$footer}
</body>
</html>
HTML;
    }

    /**
     * Hardens HTML via DOM parsing and HtmlSanitizerService defense-in-depth:
     * strips dangerous elements (script, svg, link, iframe, object, embed, meta, base),
     * all on* event handlers, CSS url(...)/@import, and entity-encoded dangerous URIs.
     */
    public function sanitizeDocumentHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $wrapped = '<!DOCTYPE html><html><head><meta charset="utf-8"></head>'
            . '<body><div id="__ammonly_pdf_root__">' . $html . '</div></body></html>';
        $loaded = $dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $loaded ? $dom->getElementById('__ammonly_pdf_root__') : null;
        if (!$root instanceof DOMElement) {
            return HtmlSanitizerService::sanitizeRichText($html);
        }

        $this->sanitizeDomSubtree($root);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= (string) $dom->saveHTML($child);
        }

        return $output;
    }

    /**
     * Constructs comprehensive W3C CSS Paged Media print styling.
     *
     * @param array<string, mixed> $options
     */
    public function buildPrintCss(array $options): string
    {
        $defaults = SqlPdfMetadataLookupRepository::loadDefaults();
        $defaultFmtKey = strtolower(trim((string) ($defaults['default_page_format'] ?? 'a4')));
        $defaultFmt = self::ALLOWED_PAGE_FORMATS[$defaultFmtKey] ?? 'A4';
        $defaultOrientKey = strtolower(trim((string) ($defaults['default_page_orientation'] ?? 'portrait')));
        $defaultOrient = self::ALLOWED_ORIENTATIONS[$defaultOrientKey] ?? 'portrait';
        $defaultMargin = (int) ($defaults['default_margin_mm'] ?? 15);

        $rawFormat = strtolower(trim((string) ($options['pageFormat'] ?? $options['format'] ?? $defaultFmt)));
        $format = self::ALLOWED_PAGE_FORMATS[$rawFormat] ?? $defaultFmt;
        $rawOrientation = strtolower(trim((string) ($options['pageOrientation'] ?? $options['orientation'] ?? '')));
        $orientation = self::ALLOWED_ORIENTATIONS[$rawOrientation] ?? $defaultOrient;
        $top = (int) ($options['margin_top'] ?? $defaultMargin);
        $bottom = (int) ($options['margin_bottom'] ?? $defaultMargin);
        $left = (int) ($options['margin_left'] ?? $defaultMargin);
        $right = (int) ($options['margin_right'] ?? $defaultMargin);

        $rawCustomCss = isset($options['css_styles']) && is_string($options['css_styles'])
            ? trim($options['css_styles'])
            : '';
        $customCss = $this->sanitizeCssText($rawCustomCss);
        // Chromium draws @page margin boxes and the page background outside the structure tree without Artifact
        // marking, which PDF/UA-1 rejects (veraPDF 7.1-3), so accessible output leaves both out.
        $isPdfUa = !empty($options['pdfua']);
        $pageCounter = $isPdfUa ? '' : '
    @bottom-right {
        content: "Page " counter(page) " of " counter(pages);
        font-size: 8pt;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        color: #64748b;
    }';
        $bodyBackground = $isPdfUa ? '' : 'background-color: #ffffff; ';

        return <<<CSS
@page {
    size: {$format} {$orientation};
    margin-top: {$top}mm;
    margin-bottom: {$bottom}mm;
    margin-left: {$left}mm;
    margin-right: {$right}mm;{$pageCounter}
}
*, *::before, *::after { box-sizing: border-box; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
body {
    margin: 0; padding: 0; {$bodyBackground}color: #1e293b;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
    font-size: 9pt; line-height: 1.45;
}
table { border-collapse: collapse; width: 100%; }
thead { display: table-header-group; }
tfoot { display: table-footer-group; }
tr { break-inside: avoid; page-break-inside: avoid; }
.pdf-page-break, .page-break { break-after: page; page-break-after: always; height: 0; display: block; }
.avoid-break, .pdf-avoid-break, .template-card-box, .template-table-wrapper {
    break-inside: avoid; page-break-inside: avoid;
}
.pdf-header-running { margin-bottom: 12px; }
.pdf-footer-running { margin-top: 12px; }
.pdf-watermark-overlay {
    position: fixed; top: 38%; left: 5%; width: 90%; text-align: center;
    font-size: 55pt; font-weight: 800; color: rgba(148, 163, 184, 0.16);
    transform: rotate(-35deg); pointer-events: none; z-index: 99999;
    text-transform: uppercase; letter-spacing: 5px; font-family: sans-serif;
}
{$customCss}
CSS;
    }

    /**
     * Sanitizes print template macros ({PAGENO}, {nbpg}) into clean print representations.
     */
    public function sanitizeMacroPlaceholders(string $content): string
    {
        $replacements = [
            '{PAGENO}'      => '<span class="pdf-counter-page"></span>',
            '{nbpg}'        => '<span class="pdf-counter-pages"></span>',
            '<pagebreak />' => '<div class="pdf-page-break"></div>',
            '<pagebreak>'   => '<div class="pdf-page-break"></div>',
        ];

        return strtr($content, $replacements);
    }

    private function sanitizeDomSubtree(DOMNode $parent): void
    {
        $toRemove = [];
        foreach ($parent->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::FORBIDDEN_TAGS, true)) {
                $toRemove[] = $child;
                continue;
            }
            if ($tag === 'style') {
                $safeCss = htmlspecialchars($this->sanitizeCssText($child->textContent), ENT_NOQUOTES, 'UTF-8');
                $child->nodeValue = $safeCss;
                $this->sanitizeElementAttributes($child, $tag);
                continue;
            }
            $this->sanitizeElementAttributes($child, $tag);
            $this->sanitizeDomSubtree($child);
        }

        foreach ($toRemove as $node) {
            $parent->removeChild($node);
        }
    }

    private function sanitizeElementAttributes(DOMElement $element, string $tag): void
    {
        $attrNames = [];
        if ($element->hasAttributes()) {
            foreach ($element->attributes as $attr) {
                $attrNames[] = $attr->name;
            }
        }

        foreach ($attrNames as $name) {
            $lower = strtolower($name);
            if ($this->isForbiddenAttributeName($lower)) {
                $element->removeAttribute($name);
                continue;
            }
            if ($lower === 'style') {
                $cleanStyle = $this->sanitizeCssText($element->getAttribute($name));
                if ($cleanStyle === '') {
                    $element->removeAttribute($name);
                } else {
                    $element->setAttribute($name, $cleanStyle);
                }
                continue;
            }
            if (in_array($lower, self::URI_ATTRIBUTES, true)) {
                $safeUri = $this->sanitizeUriValue($element->getAttribute($name), $tag, $lower);
                $element->setAttribute($name, $safeUri);
            }
        }
    }

    private function isForbiddenAttributeName(string $lowerName): bool
    {
        return str_starts_with($lowerName, 'on')
            || in_array($lowerName, ['srcdoc', 'formaction', 'xlink:href', 'xmlns:xlink'], true);
    }

    private function sanitizeUriValue(string $rawValue, string $tag, string $attr): string
    {
        $decoded = html_entity_decode($rawValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $decoded);
        if ($attr === 'srcset' || $compact === '') {
            return '';
        }
        $isRasterDataImg = $tag === 'img' && $attr === 'src' && $this->isSafeRasterDataUri($compact);
        if (str_starts_with($compact, '#') || $isRasterDataImg) {
            return $compact;
        }

        return $this->resolvePermittedWebOrRelativeUri($compact, trim($decoded), $tag, $attr);
    }

    private function resolvePermittedWebOrRelativeUri(
        string $compact,
        string $trimmedDecoded,
        string $tag,
        string $attr
    ): string {
        if ($this->isSafeRelativePath($compact)) {
            return $compact;
        }
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $compact, $m) === 1) {
            return $this->resolveSchemeUri(strtolower($m[1]), $trimmedDecoded, $tag === 'a' && $attr === 'href');
        }

        return (
            !str_contains($compact, ':')
            && !str_contains($compact, '\\')
            && !str_starts_with($compact, '//')
            && !str_contains($compact, '..')
        )
            ? $trimmedDecoded
            : '';
    }

    private function resolveSchemeUri(string $scheme, string $trimmedDecoded, bool $isAnchorHref): string
    {
        $allowed = $isAnchorHref ? ['https', 'http', 'mailto', 'tel'] : ['https', 'http'];
        if (!in_array($scheme, $allowed, true)) {
            return '';
        }
        if (!$isAnchorHref && !\App\Core\Security\Http\SsrfGuard::isUrlSafe($trimmedDecoded)) {
            return '';
        }

        return $trimmedDecoded;
    }

    private function isSafeRelativePath(string $compact): bool
    {
        return str_starts_with($compact, '/')
            && !str_starts_with($compact, '//')
            && !str_starts_with($compact, '/\\')
            && !str_contains($compact, '..');
    }

    private function isSafeRasterDataUri(string $compact): bool
    {
        return preg_match(
            '/^data:image\/(?:png|jpeg|jpg|gif|webp);base64,[a-z0-9+\/=]+$/i',
            $compact
        ) === 1;
    }

    private function sanitizeCssText(string $css): string
    {
        if (trim($css) === '') {
            return '';
        }
        $decoded = (string) preg_replace_callback(
            '/\\\\([0-9a-fA-F]{1,6})\s?/',
            static fn(array $m): string => mb_chr((int) hexdec($m[1]), 'UTF-8') ?: '',
            $css
        );
        $cleaned = (string) preg_replace('#/\*.*?\*/#s', '', $decoded);
        $cleaned = (string) preg_replace('#@import\b[^;{]*(?:;|\{[^}]*\}|$)#is', '', $cleaned);
        $cleaned = (string) preg_replace('#url\s*\([^)]*\)#is', 'none', $cleaned);
        $cleaned = (string) preg_replace('#expression\s*\([^)]*\)#is', 'none', $cleaned);
        $cleaned = (string) preg_replace('#(?:-moz-binding|behavior)\s*:[^;\}]+;?#is', '', $cleaned);

        return trim((string) preg_replace('#</?\s*style[^>]*>#i', '', strip_tags($cleaned)));
    }

    private function buildWatermarkHtml(string $watermark): string
    {
        $clean = trim($watermark);
        if ($clean === '') {
            return '';
        }

        return '<div class="pdf-watermark-overlay">'
            . htmlspecialchars($clean, ENT_QUOTES, 'UTF-8')
            . '</div>';
    }

    private function buildRunningHeader(string $headerHtml): string
    {
        $clean = trim($headerHtml);

        return $clean === '' ? '' : '<header class="pdf-header-running">' . $clean . '</header>';
    }

    private function buildRunningFooter(string $footerHtml): string
    {
        $clean = trim($footerHtml);

        return $clean === '' ? '' : '<footer class="pdf-footer-running">' . $clean . '</footer>';
    }
}
