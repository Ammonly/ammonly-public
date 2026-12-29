<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Sanitizer\MailStylesheetSanitizer;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailHtmlSanitizerInterface;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;

/**
 * Enterprise Email HTML Body Sanitizer Service.
 *
 * Enforces OWASP ASVS 5.0 sanitization using PHP 8.4 HTML5 `Dom\HTMLDocument` strict allowlist
 * traversal against active scripting, mXSS, CSS escape/image-set bypasses, phishing vectors,
 * and unauthorized remote image tracking (web bugs), while preserving responsive `<style>` rules.
 */
final readonly class MailHtmlSanitizer implements MailHtmlSanitizerInterface
{
    private const string BLOCKED_IMAGE_PLACEHOLDER = 'data:image/svg+xml;base64,'
        . 'PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMDAgMTAwIiB'
        . 'wcmVzZXJ2ZUFzcGVjdFJhdGlvPSJub25lIj48cmVjdCB4PSIxIiB5PSIxIiB3aWR0aD0iOTgiIGhlaWdod'
        . 'D0iOTgiIGZpbGw9IiNmOGZhZmMiIHN0cm9rZT0iIzk0YTNiOCIgc3Ryb2tlLXdpZHRoPSIyIiBzdHJva2Ut'
        . 'ZGFzaGFycmF5PSI2LDQiIHJ4PSIzIi8+PC9zdmc+';

    private const array DROP_SUBTREE_TAGS = [
        'script', 'style', 'link', 'base', 'meta', 'object', 'embed', 'applet',
        'iframe', 'frame', 'frameset', 'form', 'input', 'button', 'textarea',
        'select', 'option', 'svg', 'math', 'template', 'noscript', 'head', 'title',
        'audio', 'video', 'source', 'track', 'canvas', 'dialog', 'portal',
    ];

    private const array ALLOWED_TAGS = [
        'p', 'div', 'span', 'br', 'hr', 'a', 'b', 'strong', 'i', 'em', 'u', 's',
        'del', 'ins', 'sub', 'sup', 'small', 'mark', 'code', 'pre', 'blockquote',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup',
        'col', 'img', 'font', 'center', 'section', 'article', 'header', 'footer',
        'bdi', 'bdo', 'wbr', 'abbr', 'time', 'details', 'summary', 'figure', 'figcaption',
    ];

    private const array ALLOWED_ATTRIBUTES = [
        'href', 'src', 'srcset', 'alt', 'title', 'width', 'height', 'style', 'class', 'dir', 'lang',
        'align', 'valign', 'border', 'cellpadding', 'cellspacing', 'colspan', 'rowspan',
        'bgcolor', 'color', 'face', 'size', 'target', 'rel', 'data-blocked-src', 'background',
        'datetime', 'open',
    ];

    private const array ALLOWED_LINK_SCHEMES = ['https', 'http', 'mailto', 'tel'];
    private const array ALLOWED_IMAGE_SCHEMES = ['https', 'http', 'cid'];
    private const string SAFE_DATA_IMAGE_REGEX = '#^data:image/(?:png|jpeg|gif|webp);base64,[a-z0-9+/=]+$#i';
    private const string BLOCKED_URL_FALLBACK = 'about:blank#blocked-url';
    private const string CONTROL_CHARS_REGEX = '/\p{Cc}+/u';

    /** {@inheritdoc} */
    public function sanitize(string $rawHtml, bool $allowRemoteImages = false): array
    {
        $trimmed = trim($rawHtml);
        if ($trimmed === '') {
            return ['html' => '', 'hasBlockedImages' => false];
        }

        $styleResult = (new MailStylesheetSanitizer())->extractAndSanitize($trimmed, $allowRemoteImages);
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $trimmed . '</body></html>';
        $doc = HTMLDocument::createFromString($wrapped, LIBXML_NOERROR | LIBXML_COMPACT);
        $body = $doc->body;
        if ($body === null) {
            return ['html' => '', 'hasBlockedImages' => false];
        }

        $hasBlockedImages = $styleResult['hasBlockedImages'];
        $this->sanitizeChildNodes($body, $allowRemoteImages, $hasBlockedImages);
        $styleTag = $styleResult['css'] !== ''
            ? '<style id="ammonly-mail-styles">' . $styleResult['css'] . '</style>'
            : '';

        return [
            'html'             => $styleTag . $body->innerHTML,
            'hasBlockedImages' => $hasBlockedImages,
        ];
    }

    private function sanitizeChildNodes(Node $parent, bool $allowRemoteImages, bool &$hasBlockedImages): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child->nodeType === XML_COMMENT_NODE) {
                $parent->removeChild($child);
                continue;
            }
            if (!($child instanceof Element)) {
                continue;
            }

            $tag = strtolower($child->localName ?? $child->tagName);
            if (in_array($tag, self::DROP_SUBTREE_TAGS, true)) {
                $parent->removeChild($child);
                continue;
            }

            $this->sanitizeChildNodes($child, $allowRemoteImages, $hasBlockedImages);

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                $this->unwrapElement($parent, $child);
                continue;
            }

            $this->sanitizeElementAttributes($child, $tag, $allowRemoteImages, $hasBlockedImages);
        }
    }

    private function unwrapElement(Node $parent, Element $element): void
    {
        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }
        $parent->removeChild($element);
    }

    private function sanitizeElementAttributes(
        Element $el,
        string $tag,
        bool $allowRemoteImages,
        bool &$hasBlockedImages,
    ): void {
        $removeList = [];
        $updates = [];

        foreach ($el->attributes as $attr) {
            $name = $attr->nodeName;
            $lower = strtolower($name);
            $val = $attr->nodeValue ?? '';

            if (
                $lower === 'data-blocked-src'
                || str_starts_with($lower, 'on')
                || !in_array($lower, self::ALLOWED_ATTRIBUTES, true)
            ) {
                $removeList[] = $name;
                continue;
            }

            $this->evaluateAttributePolicy(
                $lower,
                $name,
                $val,
                $allowRemoteImages,
                $hasBlockedImages,
                $removeList,
                $updates
            );
        }

        foreach ($removeList as $attrName) {
            $el->removeAttribute($attrName);
        }
        foreach ($updates as $attrName => $attrVal) {
            $el->setAttribute($attrName, $attrVal);
        }

        $this->finalizeElementSecurityAttributes($el, $tag, isset($updates['data-blocked-src']));
    }

    private function finalizeElementSecurityAttributes(Element $el, string $tag, bool $isBlockedImage): void
    {
        if ($tag === 'a') {
            $el->setAttribute('target', '_blank');
            $el->setAttribute('rel', 'noopener noreferrer');
        }
        if ($tag === 'img' && $isBlockedImage) {
            $existingClass = trim($el->getAttribute('class') ?? '');
            $classes = $existingClass !== '' ? $existingClass . ' mail-img-blocked' : 'mail-img-blocked';
            $el->setAttribute('class', $classes);
        }
    }

    /**
     * @param list<string>          $removeList
     * @param array<string, string> $updates
     */
    private function evaluateAttributePolicy(
        string $lower,
        string $rawName,
        string $val,
        bool $allowRemoteImages,
        bool &$hasBlockedImages,
        array &$removeList,
        array &$updates,
    ): void {
        if ($lower === 'background' || $lower === 'srcset') {
            $decodedVal = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!$allowRemoteImages && $this->containsRemoteUrlCandidate($decodedVal)) {
                $hasBlockedImages = true;
            }
            $removeList[] = $rawName;
            return;
        }

        if ($lower === 'href') {
            $updates['href'] = $this->sanitizeUrlValue($val, false);
            return;
        }

        if ($lower === 'src') {
            $this->evaluateSrcAttribute($val, $allowRemoteImages, $hasBlockedImages, $updates);
            return;
        }

        if ($lower === 'style') {
            $cleanStyle = $this->sanitizeCssDeclaration($val, $allowRemoteImages, $hasBlockedImages);
            if ($cleanStyle === '') {
                $removeList[] = $rawName;
            } else {
                $updates['style'] = $cleanStyle;
            }
        }
    }

    /** @param array<string, string> $updates */
    private function evaluateSrcAttribute(
        string $val,
        bool $allowRemoteImages,
        bool &$hasBlockedImages,
        array &$updates
    ): void {
        $cleanUrl = $this->sanitizeUrlValue($val, true);
        if (!$allowRemoteImages && $this->isRemoteImageTarget($cleanUrl)) {
            $hasBlockedImages = true;
            $updates['data-blocked-src'] = trim($cleanUrl);
            $updates['src'] = self::BLOCKED_IMAGE_PLACEHOLDER;
            return;
        }

        $updates['src'] = $cleanUrl;
    }

    private function isRemoteImageTarget(string $cleanUrl): bool
    {
        $trimmed = trim($cleanUrl);
        if ($trimmed === '' || str_starts_with($trimmed, 'about:blank#blocked')) {
            return false;
        }

        return !str_starts_with(strtolower($trimmed), 'cid:')
            && preg_match(self::SAFE_DATA_IMAGE_REGEX, $trimmed) !== 1;
    }

    private function containsRemoteUrlCandidate(string $rawText): bool
    {
        if (preg_match('#(?:https?:|//)#i', $rawText) === 1) {
            return true;
        }

        return preg_match('/\b(?!cid:|data:)[a-z][a-z0-9+.-]*:[^\s"\'()<>]+/i', $rawText) === 1;
    }

    private function sanitizeUrlValue(string $rawVal, bool $forImage = false): string
    {
        $decoded = html_entity_decode($rawVal, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = (string) preg_replace('/[\p{Cc}\s]+/u', '', $decoded);
        if ($compact === '' || str_contains($compact, '\\')) {
            return $compact === '' ? '' : self::BLOCKED_URL_FALLBACK;
        }

        if (!$forImage && str_starts_with($compact, '#')) {
            return (string) preg_replace(self::CONTROL_CHARS_REGEX, '', trim($decoded));
        }

        return (str_starts_with($compact, '//') && !str_starts_with($compact, '///'))
            ? $compact
            : $this->sanitizeSchemedUrl($decoded, $compact, $forImage);
    }

    private function sanitizeSchemedUrl(string $decoded, string $compact, bool $forImage): string
    {
        if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $compact, $m) !== 1) {
            return self::BLOCKED_URL_FALLBACK;
        }

        $scheme = strtolower($m[1]);
        if ($forImage && $scheme === 'data') {
            return preg_match(self::SAFE_DATA_IMAGE_REGEX, $compact) === 1
                ? $compact
                : 'about:blank#blocked-data:';
        }

        $allowedSchemes = $forImage ? self::ALLOWED_IMAGE_SCHEMES : self::ALLOWED_LINK_SCHEMES;
        return in_array($scheme, $allowedSchemes, true)
            ? (string) preg_replace(self::CONTROL_CHARS_REGEX, '', trim($decoded))
            : 'about:blank#blocked-' . $scheme . ':';
    }

    private function sanitizeCssDeclaration(string $css, bool $allowRemoteImages, bool &$hasBlockedImages): string
    {
        $decoded = html_entity_decode($css, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $withoutComments = (string) preg_replace('#/\*.*?\*/#s', '', $decoded);
        $withoutCtl = (string) preg_replace(self::CONTROL_CHARS_REGEX, '', $withoutComments);

        $safeDeclarations = [];
        foreach (\App\Core\Security\Sanitizer\InlineStyleSanitizer::splitDeclarations($withoutCtl) as $rawDecl) {
            $sanitizedDecl = $this->sanitizeSingleCssRule(trim($rawDecl), $allowRemoteImages, $hasBlockedImages);
            if ($sanitizedDecl !== '') {
                $safeDeclarations[] = $sanitizedDecl;
            }
        }

        return implode('; ', $safeDeclarations);
    }

    private function sanitizeSingleCssRule(string $decl, bool $allowRemoteImages, bool &$hasBlockedImages): string
    {
        if (
            $decl === ''
            || str_contains($decl, '\\')
            || preg_match('/(?:expression|behavior|-moz-binding|@import|javascript\s*:|vbscript\s*:)/i', $decl) === 1
        ) {
            return '';
        }

        if (preg_match('/(?:-webkit-)?image-set\s*\(/i', $decl) === 1) {
            if (!$allowRemoteImages && $this->containsRemoteUrlCandidate($decl)) {
                $hasBlockedImages = true;
            }
            $decl = (string) preg_replace('/(?:-webkit-)?image-set\s*\([^;]*\)/i', 'none', $decl);
        }

        $decl = $this->sanitizeCssUrls($decl, $allowRemoteImages, $hasBlockedImages);
        $decl = (string) preg_replace('/position\s*:\s*(?:fixed|sticky|absolute)/i', 'position: relative', $decl);
        return (string) preg_replace('/z-index\s*:\s*(?:\d{3,}|[0-9.]+e[+-]?\d+)/i', 'z-index: 1', $decl);
    }

    private function sanitizeCssUrls(string $decl, bool $allowRemoteImages, bool &$hasBlockedImages): string
    {
        return (string) preg_replace_callback(
            '/url\s*\(\s*(["\']?)(.*?)\1\s*\)/i',
            function (array $matches) use ($allowRemoteImages, &$hasBlockedImages): string {
                $cleanTarget = $this->sanitizeUrlValue($matches[2], true);
                if ($cleanTarget === '' || str_starts_with($cleanTarget, 'about:blank#blocked')) {
                    return 'none';
                }
                if (!$allowRemoteImages && $this->isRemoteImageTarget($cleanTarget)) {
                    $hasBlockedImages = true;
                    return 'none';
                }
                return 'url("' . str_replace(['"', "'", ')', '('], '', $cleanTarget) . '")';
            },
            $decl
        );
    }
}
