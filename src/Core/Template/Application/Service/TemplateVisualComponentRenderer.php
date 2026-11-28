<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\Renderer\TemplateCodeRenderer;
use App\Core\Template\Application\Service\Renderer\TemplateTableRenderer;

/**
 * Facade renderer for visual HTML and inline SVG components for document templates.
 *
 * Provides branding logos, line-item data tables, QR codes, barcodes,
 * bank transfer snippets, verification badges, and sparkline charts.
 */
final readonly class TemplateVisualComponentRenderer
{
    private TemplateTableRenderer $tableRenderer;
    private TemplateCodeRenderer $codeRenderer;

    /**
     * TemplateVisualComponentRenderer constructor.
     *
     * @param (callable(float|int|string|null, string): string)|null $currencyFormatter Optional currency formatter.
     * @param TemplateTableRenderer|null                             $tableRenderer    Optional table renderer.
     * @param TemplateCodeRenderer|null                              $codeRenderer     Optional code renderer.
     */
    public function __construct(
        private mixed $currencyFormatter = null,
        ?TemplateTableRenderer $tableRenderer = null,
        ?TemplateCodeRenderer $codeRenderer = null
    ) {
        $this->tableRenderer = $tableRenderer ?? new TemplateTableRenderer($this->currencyFormatter);
        $this->codeRenderer = $codeRenderer ?? new TemplateCodeRenderer($this->currencyFormatter);
    }

    /**
     * Renders responsive inline SVG / HTML company brand logo.
     *
     * @param int    $maxWidth  Maximum width in pixels.
     * @param int    $maxHeight Maximum height in pixels.
     * @param string $alt       Alternative accessibility text.
     * @return string HTML/SVG logo markup.
     */
    public function companyLogo(int $maxWidth = 180, int $maxHeight = 60, string $alt = 'Company Logo'): string
    {
        $safeAlt = htmlspecialchars($alt, ENT_QUOTES, 'UTF-8');

        return sprintf(
            '<div class="template-logo-box" style="display:inline-block;max-width:%dpx;max-height:%dpx;">'
            . '<svg width="%d" height="%d" viewBox="0 0 180 50" fill="none" xmlns="http://www.w3.org/2000/svg" '
            . 'aria-label="%s">'
            . '<rect width="180" height="50" rx="6" fill="#0f172a"/>'
            . '<circle cx="28" cy="25" r="14" fill="#3b82f6"/>'
            . '<path d="M22 25L26 29L34 21" stroke="#ffffff" stroke-width="3" stroke-linecap="round"/>'
            . '<text x="52" y="32" font-family="sans-serif" font-size="20" font-weight="bold" fill="#ffffff">'
            . 'AMMONLY</text></svg></div>',
            $maxWidth,
            $maxHeight,
            $maxWidth,
            $maxHeight,
            $safeAlt
        );
    }

    /**
     * Generates styled HTML table for related line items or child entities.
     *
     * @param string               $relationName Relation or dataset name.
     * @param array<int, string>   $columns      Column keys to display.
     * @param array<string, mixed> $options      Display options (title, show_total, record, items).
     * @return string Rendered HTML table markup.
     */
    public function relatedTable(string $relationName, array $columns = [], array $options = []): string
    {
        return $this->tableRenderer->render($relationName, $columns, $options);
    }

    /**
     * Generates lightweight vector SVG QR Code representation.
     *
     * @param string $data Data string to encode.
     * @param int    $size Pixel dimension of the code square.
     * @return string SVG QR code markup.
     */
    public function qrCode(string $data, int $size = 120): string
    {
        return $this->codeRenderer->qrCode($data, $size);
    }

    /**
     * Generates vector barcode representation.
     *
     * @param string $code Numeric or alphanumeric code string.
     * @param string $type Barcode specification (e.g. C128).
     * @return string SVG Barcode markup.
     */
    public function barcode(string $code, string $type = 'C128'): string
    {
        return $this->codeRenderer->barcode($code, $type);
    }

    /**
     * Generates Polish standard ZBP / EPC-QR bank transfer barcode snippet with details.
     *
     * @param string           $account   Bank account number (IBAN / 26 digits).
     * @param string           $recipient Recipient business name.
     * @param float|int|string $amount    Transfer amount in currency units.
     * @param string           $title     Payment title / reference.
     * @param string           $currency  Currency code (default PLN).
     * @return string Rendered HTML bank transfer block.
     */
    public function bankTransferQr(
        string $account,
        string $recipient,
        float|int|string $amount,
        string $title,
        string $currency = 'PLN'
    ): string {
        return $this->codeRenderer->bankTransferQr($account, $recipient, $amount, $title, $currency);
    }

    /**
     * Generates a digital verification badge with cryptographic SHA-256 hash.
     *
     * @param string      $hash    Cryptographic document verification hash.
     * @param string|null $baseUrl Optional verification URL root.
     * @return string Rendered HTML verification badge.
     */
    public function verificationBadge(string $hash, ?string $baseUrl = null): string
    {
        return $this->codeRenderer->verificationBadge($hash, $baseUrl);
    }

    /**
     * Generates inline vector SVG sparkline chart (bar or line) without external JS.
     *
     * @param array<int, float|int> $values Numeric data series.
     * @param string                $type   Chart format: 'bar' or 'line'.
     * @param int                   $width  SVG width in pixels.
     * @param int                   $height SVG height in pixels.
     * @param string                $color  Primary chart fill/stroke color.
     * @return string Inline SVG chart markup.
     */
    public function chartSparkline(
        array $values,
        string $type = 'bar',
        int $width = 120,
        int $height = 32,
        string $color = '#2563eb'
    ): string {
        if ($values === []) {
            $values = [10, 25, 40, 30, 50, 65, 80];
        }

        $min = min($values);
        $max = max($values);
        $range = ($max - $min) > 0 ? ($max - $min) : 1.0;
        $count = count($values);
        $safeColor = htmlspecialchars($color, ENT_QUOTES, 'UTF-8');

        if ($type === 'line') {
            return $this->renderSparklinePolyline($values, $min, $range, $count, $width, $height, $safeColor);
        }

        return $this->renderSparklineBars($values, $min, $range, $count, $width, $height, $safeColor);
    }

    /**
     * Emits clean CSS page break markup for PDF rendering engines.
     *
     * @return string Page-break HTML snippet.
     */
    public function pageBreak(): string
    {
        return '<div class="pdf-page-break" style="page-break-after: always; break-after: page;"></div>';
    }

    /**
     * Renders standard status badge tag.
     *
     * @param string|int|null $status Status key code.
     * @param string          $label  Optional display label.
     * @return string HTML status badge markup.
     */
    public function statusBadge(string|int|null $status, string $label = ''): string
    {
        $statusStr = (string)($status ?? 'default');
        $displayLabel = $label !== '' ? $label : ucfirst($statusStr);

        $colorMap = [
            'active'    => '#10b981',
            'closed'    => '#64748b',
            'pending'   => '#f59e0b',
            'urgent'    => '#ef4444',
            'in_prog'   => '#3b82f6',
            'completed' => '#10b981',
        ];

        $bgColor = $colorMap[strtolower($statusStr)] ?? '#64748b';

        return sprintf(
            '<span class="template-status-badge" style="display:inline-block;padding:2px 8px;'
            . 'font-size:8pt;font-weight:600;color:#ffffff;background-color:%s;border-radius:4px;">%s</span>',
            $bgColor,
            htmlspecialchars($displayLabel, ENT_QUOTES, 'UTF-8')
        );
    }

    /**
     * Renders SVG polyline for sparkline chart.
     */
    private function renderSparklinePolyline(
        array $values,
        float|int $min,
        float|int $range,
        int $count,
        int $width,
        int $height,
        string $safeColor
    ): string {
        $points = [];
        $step = $count > 1 ? ($width - 8) / ($count - 1) : 0;
        foreach (array_values($values) as $i => $val) {
            $x = 4 + ($i * $step);
            $normalized = ($val - $min) / $range;
            $y = ($height - 4) - ($normalized * ($height - 8));
            $points[] = sprintf('%.1f,%.1f', $x, $y);
        }

        return sprintf(
            '<svg class="template-sparkline" width="%d" height="%d" viewBox="0 0 %d %d" '
            . 'xmlns="http://www.w3.org/2000/svg" style="vertical-align:middle;">'
            . '<polyline fill="none" stroke="%s" stroke-width="2" stroke-linecap="round" '
            . 'stroke-linejoin="round" points="%s"/></svg>',
            $width,
            $height,
            $width,
            $height,
            $safeColor,
            implode(' ', $points)
        );
    }

    /**
     * Renders SVG rect bars for sparkline chart.
     */
    private function renderSparklineBars(
        array $values,
        float|int $min,
        float|int $range,
        int $count,
        int $width,
        int $height,
        string $safeColor
    ): string {
        $barWidth = max(2, (int)floor(($width - ($count * 2)) / $count));
        $bars = '';
        foreach (array_values($values) as $i => $val) {
            $x = $i * ($barWidth + 2) + 2;
            $normalized = ($val - $min) / $range;
            $barHeight = max(2, (int)round($normalized * ($height - 4)));
            $y = $height - $barHeight;
            $bars .= sprintf(
                '<rect x="%d" y="%d" width="%d" height="%d" fill="%s" rx="1"/>',
                $x,
                $y,
                $barWidth,
                $barHeight,
                $safeColor
            );
        }

        return sprintf(
            '<svg class="template-sparkline" width="%d" height="%d" viewBox="0 0 %d %d" '
            . 'xmlns="http://www.w3.org/2000/svg" style="vertical-align:middle;">%s</svg>',
            $width,
            $height,
            $width,
            $height,
            $bars
        );
    }
}
