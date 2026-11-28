<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Shared\Infrastructure\Filesystem\SafeFile;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;
use Dom\Element;
use Dom\Node;
use Dom\XMLDocument;
use Dom\XPath;
use InvalidArgumentException;

/**
 * Enterprise SVG & XML Sanitizer Service.
 *
 * Implements SvgXmlSanitizerServiceInterface using strict DOM allowlist validation to drop
 * XML processing instructions (`<?xml-stylesheet ...?>`), comments, entity references,
 * SMIL animation elements (`<set>`, `<animate*>`), `<foreignObject>`, scripts, event handlers,
 * CSS backslash escapes (`u\72l(...)`), and non-fragment / dangerous URI vectors.
 *
 * @package App\Core\Security\Sanitizer
 */
final readonly class SvgXmlSanitizerService implements SvgXmlSanitizerServiceInterface
{
    private const array FORBIDDEN_NODE_TYPES = [
        XML_PI_NODE,
        XML_COMMENT_NODE,
        XML_ENTITY_REF_NODE,
        XML_DOCUMENT_TYPE_NODE,
    ];

    private const array ALLOWED_TAGS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'metadata',
        'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern',
        'filter', 'fegaussianblur', 'feoffset', 'feblend', 'fecolormatrix', 'femerge', 'femergenode',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'image',
    ];

    private const array ALLOWED_ATTRIBUTES = [
        'id', 'class', 'width', 'height', 'viewbox', 'preserveaspectratio', 'xmlns', 'xmlns:xlink', 'version',
        'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'd', 'points',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap',
        'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity',
        'transform', 'gradientunits', 'gradienttransform', 'offset', 'stop-color', 'stop-opacity',
        'clip-path', 'clip-rule', 'mask', 'filter', 'stddeviation', 'dx', 'dy', 'in', 'in2',
        'mode', 'type', 'values', 'result', 'font-family', 'font-size', 'font-weight',
        'font-style', 'text-anchor', 'dominant-baseline', 'letter-spacing',
        'href', 'xlink:href', 'role', 'aria-label', 'aria-hidden', 'focusable', 'style',
    ];

    /**
     * {@inheritdoc}
     */
    public function sanitize(string $content): string
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/<!DOCTYPE\b|<!ENTITY\b/i', $trimmed) === 1) {
            throw new InvalidArgumentException('DOCTYPE and XML entity declarations are forbidden in SVG.');
        }

        $dom = $this->parseXmlDocument($trimmed);
        $this->stripForbiddenNonElementNodes($dom);
        $this->enforceTagAllowlist($dom);

        $root = $dom->documentElement;
        if ($root === null) {
            return '';
        }

        $this->enforceAttributeAllowlist($dom);
        $sanitized = $dom->saveXml($root);

        return is_string($sanitized) ? $sanitized : '';
    }

    /**
     * {@inheritdoc}
     *
     * Rejects symlinks, validates optional sandbox base directory via `SafeStoragePathResolver`,
     * writes atomically via a temporary file + rename, and throws `RuntimeException` on I/O error.
     */
    public function sanitizeFile(string $filePath, ?string $allowedBaseDir = null): void
    {
        if (is_link($filePath)) {
            throw new InvalidArgumentException(sprintf('Refusing to sanitize symlink target "%s".', $filePath));
        }

        $targetPath = $this->resolveSanitizableFilePath($filePath, $allowedBaseDir);
        if (!is_file($targetPath) || !is_readable($targetPath) || !is_writable($targetPath)) {
            throw new InvalidArgumentException(sprintf('File %s is inaccessible.', $filePath));
        }

        try {
            $raw = SafeFile::read($targetPath);
        } catch (SafeFilesystemException $e) {
            throw new SafeFilesystemException(sprintf('Failed to read SVG file "%s".', $targetPath), 0, $e);
        }

        $clean = $this->sanitize($raw);
        $this->writeAtomically($targetPath, $clean);
    }

    private function resolveSanitizableFilePath(string $filePath, ?string $allowedBaseDir): string
    {
        if ($allowedBaseDir === null) {
            return $filePath;
        }

        $realBase = realpath($allowedBaseDir);
        $realTarget = realpath($filePath);
        if (
            $realBase === false
            || !is_dir($realBase)
            || $realTarget === false
            || !SafeStoragePathResolver::isWithinBoundary($realBase, $realTarget)
        ) {
            throw new InvalidArgumentException(
                sprintf('File "%s" lies outside allowed sandbox directory "%s".', $filePath, $allowedBaseDir)
            );
        }

        $relative = ltrim(substr($realTarget, strlen(rtrim($realBase, DIRECTORY_SEPARATOR))), DIRECTORY_SEPARATOR);
        $resolved = SafeStoragePathResolver::resolveWritable($realBase, $relative);
        if ($resolved === null) {
            throw new InvalidArgumentException(
                sprintf('File "%s" failed writable sandbox validation.', $filePath)
            );
        }

        return $resolved;
    }

    private function writeAtomically(string $targetPath, string $content): void
    {
        $dir = dirname($targetPath);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new SafeFilesystemException(sprintf('Target directory "%s" is not writable.', $dir));
        }

        $tempPath = $dir . DIRECTORY_SEPARATOR . '.svg_clean_' . bin2hex(random_bytes(8)) . '.tmp';
        $written = false;
        set_error_handler(static fn(): bool => true);
        try {
            $bytes = file_put_contents($tempPath, $content, LOCK_EX);
            if ($bytes === false || $bytes !== strlen($content)) {
                throw new SafeFilesystemException(
                    sprintf('Failed to write sanitized SVG temporary file "%s".', $tempPath)
                );
            }
            $written = true;
            if (!rename($tempPath, $targetPath)) {
                throw new SafeFilesystemException(sprintf('Failed to atomically replace SVG file "%s".', $targetPath));
            }
        } catch (SafeFilesystemException $e) {
            if ($written && is_file($tempPath) && !is_link($tempPath)) {
                unlink($tempPath);
            }
            throw $e;
        } finally {
            restore_error_handler();
        }
    }

    private function parseXmlDocument(string $trimmed): XMLDocument
    {
        $previousUse = libxml_use_internal_errors(true);
        try {
            return XMLDocument::createFromString($trimmed, LIBXML_NONET);
        } catch (\DOMException $e) {
            throw new InvalidArgumentException('Malformed or unsafe XML payload.', 0, $e);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUse);
        }
    }

    private function stripForbiddenNonElementNodes(XMLDocument $dom): void
    {
        $xpath = new XPath($dom);
        $piAndComments = $xpath->query('//processing-instruction() | //comment()');
        $toRemove = [];

        /** @var Node $node */
        foreach ($piAndComments as $node) {
            $toRemove[] = $node;
        }

        $stack = [$dom];
        while ($stack !== []) {
            $current = array_pop($stack);
            foreach ($current->childNodes as $child) {
                if (in_array($child->nodeType, self::FORBIDDEN_NODE_TYPES, true)) {
                    $toRemove[] = $child;
                    continue;
                }
                if ($child->hasChildNodes()) {
                    $stack[] = $child;
                }
            }
        }

        foreach (array_reverse($toRemove) as $forbidden) {
            $forbidden->parentNode?->removeChild($forbidden);
        }
    }

    private function enforceTagAllowlist(XMLDocument $dom): void
    {
        $xpath = new XPath($dom);
        $elements = $xpath->query('//*');
        $toRemove = [];

        /** @var Node $node */
        foreach ($elements as $node) {
            if ($node instanceof Element) {
                $localName = strtolower($node->localName ?? $node->nodeName);
                if (!in_array($localName, self::ALLOWED_TAGS, true)) {
                    $toRemove[] = $node;
                }
            }
        }

        foreach (array_reverse($toRemove) as $disallowed) {
            $disallowed->parentNode?->removeChild($disallowed);
        }
    }

    private function enforceAttributeAllowlist(XMLDocument $dom): void
    {
        $xpath = new XPath($dom);
        $elements = $xpath->query('//*');

        /** @var Node $node */
        foreach ($elements as $node) {
            if ($node instanceof Element) {
                $this->sanitizeElementAttributes($node);
            }
        }
    }

    private function sanitizeElementAttributes(Element $element): void
    {
        $tagName = strtolower($element->localName ?? $element->nodeName);
        $attrsToRemove = [];
        $styleUpdates = [];

        foreach ($element->attributes as $attr) {
            $rawName = $attr->nodeName;
            $lowerName = strtolower($rawName);
            $rawVal = $attr->nodeValue ?? '';

            if (!$this->isAllowedAttribute($tagName, $lowerName, $rawVal)) {
                $attrsToRemove[] = $rawName;
                continue;
            }

            if ($lowerName === 'style') {
                $cleanStyle = $this->sanitizeSvgStyle($rawVal);
                if ($cleanStyle === '') {
                    $attrsToRemove[] = $rawName;
                } else {
                    $styleUpdates[$rawName] = $cleanStyle;
                }
            }
        }

        foreach ($attrsToRemove as $attrName) {
            $element->removeAttribute($attrName);
        }
        foreach ($styleUpdates as $attrName => $cleanStyle) {
            $element->setAttribute($attrName, $cleanStyle);
        }
    }

    private function isAllowedAttribute(string $tagName, string $attrName, string $value): bool
    {
        if (str_starts_with($attrName, 'on') || !in_array($attrName, self::ALLOWED_ATTRIBUTES, true)) {
            return false;
        }

        if ($attrName === 'href' || $attrName === 'xlink:href') {
            return $this->isSafeSvgReference($tagName, $value);
        }

        $normalized = strtolower((string) preg_replace('/[\p{Cc}\s]+/u', '', $value));
        $hasExternalFuncUrl = preg_match('/url\((?!["\']?#)/i', $normalized) === 1;

        return $attrName === 'style' || (
            !$hasExternalFuncUrl
            && !str_contains($normalized, '\\')
            && !str_contains($normalized, 'javascript:')
            && !str_contains($normalized, 'vbscript:')
            && !str_contains($normalized, 'data:text/')
        );
    }

    private function isSafeSvgReference(string $tagName, string $value): bool
    {
        $normalized = (string) preg_replace('/[\p{Cc}\s]+/u', '', $value);
        if ($normalized === '') {
            return false;
        }
        if (str_starts_with($normalized, '#')) {
            return preg_match('/^#[\w.\-:]+$/', $normalized) === 1;
        }

        return $tagName === 'image'
            && preg_match('#^data:image/(?:png|jpeg|webp|gif);base64,[a-z\d+/=]+$#i', $normalized) === 1;
    }

    private function sanitizeSvgStyle(string $style): string
    {
        return InlineStyleSanitizer::sanitizeSvgStyle($style);
    }
}
