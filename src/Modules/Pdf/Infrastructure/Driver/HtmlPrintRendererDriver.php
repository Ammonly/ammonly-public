<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Infrastructure\Driver;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Universal HTML Print Renderer Driver.
 *
 * Wraps HTML content in a self-contained CSS Paged Media container
 * with instant browser print integration and high-fidelity print styles.
 *
 * @package App\Modules\Pdf\Infrastructure\Driver
 */
final class HtmlPrintRendererDriver implements PdfRendererDriverInterface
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

    private readonly ChromiumDocumentAssembler $assembler;

    /**
     * HtmlPrintRendererDriver constructor.
     *
     * @param ChromiumDocumentAssembler|null $assembler Optional document assembler for sanitization.
     */
    public function __construct(?ChromiumDocumentAssembler $assembler = null)
    {
        $this->assembler = $assembler ?? new ChromiumDocumentAssembler();
    }

    /**
     * Renders self-contained printable HTML document.
     *
     * @param string               $html    Composed HTML content.
     * @param array<string, mixed> $options Rendering configuration options.
     * @return string Printable HTML markup document.
     */
    public function renderPdf(string $html, array $options = []): string
    {
        $rawFormat = strtolower(trim((string) ($options['pageFormat'] ?? $options['format'] ?? 'A4')));
        $format = self::ALLOWED_PAGE_FORMATS[$rawFormat] ?? 'A4';
        $rawOrientation = strtolower(trim((string) ($options['pageOrientation'] ?? $options['orientation'] ?? '')));
        $orientation = self::ALLOWED_ORIENTATIONS[$rawOrientation] ?? 'portrait';
        $marginTop = (int) ($options['margin_top'] ?? 15);
        $marginBottom = (int) ($options['margin_bottom'] ?? 15);
        $marginLeft = (int) ($options['margin_left'] ?? 15);
        $marginRight = (int) ($options['margin_right'] ?? 15);
        $headerHtml = (string) ($options['header_html'] ?? '');
        $footerHtml = (string) ($options['footer_html'] ?? '');
        $cssStyles = (string) ($options['css_styles'] ?? '');

        $cleanHtml = $this->assembler->sanitizeDocumentHtml($html);
        $cleanHeader = $headerHtml !== '' ? $this->assembler->sanitizeDocumentHtml($headerHtml) : '';
        $cleanFooter = $footerHtml !== '' ? $this->assembler->sanitizeDocumentHtml($footerHtml) : '';
        $noComments = (string) preg_replace('#/\*.*?\*/#s', '', $cssStyles);
        $noEscapes = (string) preg_replace('/\\\\[0-9a-fA-F]{1,6}\s?/', '', $noComments);
        $cleanCss = (string) preg_replace('#@import\s+[^;]+;?#is', '', $noEscapes);
        $cleanCss = (string) preg_replace('#(?:url|expression)\s*\([^)]*\)#is', 'none', $cleanCss);
        $cleanCss = (string) preg_replace('#-moz-binding\s*:[^;]+;?#is', '', $cleanCss);
        $cleanCss = (string) preg_replace('#</?\s*(?:style|script)[^>]*>#i', '', strip_tags($cleanCss));

        return '<!DOCTYPE html>'
            . '<html lang="en"><head><meta charset="UTF-8">'
            . '<title>' . htmlspecialchars((string) ($options['title'] ?? 'Document'), ENT_QUOTES, 'UTF-8') . '</title>'
            . '<style>'
            . '@page { size: ' . $format . ' ' . $orientation . '; margin: '
            . $marginTop . 'mm ' . $marginRight . 'mm ' . $marginBottom . 'mm ' . $marginLeft . 'mm; }'
            . 'body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; '
            . 'font-size: 11pt; color: #1e293b; background: #ffffff; margin: 0; padding: 0; }'
            . '.pdf-page-container { width: 100%; box-sizing: border-box; }'
            . '.pdf-header-container { margin-bottom: 20px; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px; }'
            . '.pdf-footer-container { margin-top: 30px; border-top: 1px solid #e2e8f0; padding-top: 10px; '
            . 'font-size: 9pt; color: #64748b; }'
            . '.pdf-page-break { page-break-after: always; break-after: page; }'
            . 'table { page-break-inside: auto; border-collapse: collapse; width: 100%; }'
            . 'tr { page-break-inside: avoid; page-break-after: auto; }'
            . 'thead { display: table-header-group; }'
            . 'tfoot { display: table-footer-group; }'
            . '@media print { body { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }'
            . $cleanCss
            . '</style></head><body>'
            . '<main class="pdf-page-container">'
            . ($cleanHeader !== '' ? '<header class="pdf-header-container">' . $cleanHeader . '</header>' : '')
            . '<section class="pdf-body-content">' . $cleanHtml . '</section>'
            . ($cleanFooter !== '' ? '<footer class="pdf-footer-container">' . $cleanFooter . '</footer>' : '')
            . '</main></body></html>';
    }
}
