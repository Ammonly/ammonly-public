<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\BlockCompiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Template\Domain\Model\TemplateBlock;

/**
 * Layout, typography, and conditional block compiler.
 *
 * Compiles structural layout primitives, fields, labels, text blocks,
 * and conditional logic containers into HTML/Twig markup with strict CSS/URL/identifier sanitization.
 *
 * @package App\Core\Template\Application\Service\BlockCompiler
 */
final class TemplateLayoutBlockCompiler
{
    public const string DEFAULT_RECORD_ID_OR_PREFIX = '{{ record.prefix_number|default(record.id) }}';

    private const string DIV_CLOSE = '</div>';

    /** Compiles inline single-line text primitive. */
    public function compileTextInline(TemplateBlock $block): string
    {
        $props = $block->props;
        $source = (string)($props['source'] ?? 'field');
        $rawTag = (string)($props['tag'] ?? 'div');
        $tag = in_array($rawTag, ['div', 'span', 'h1', 'h2', 'h3', 'h4'], true) ? $rawTag : 'div';
        $align = TemplateBlockSanitizer::sanitizeCssAlign((string)($props['align'] ?? 'left'));
        $weight = TemplateBlockSanitizer::sanitizeCssFontWeight((string)($props['font_weight'] ?? 'normal'));

        $valExpr = match ($source) {
            'static'   => TemplateBlockSanitizer::escapeStaticText((string)($props['content'] ?? '')),
            'template' => HtmlSanitizerService::sanitizeRichText((string)($props['content'] ?? '')),
            default    => $this->resolveValueExpr(
                (string)($props['field_key'] ?? 'name'),
                (string)($props['format'] ?? 'text')
            ),
        };

        return sprintf(
            '<%s class="template-text-inline" style="text-align:%s;font-weight:%s;margin:4px 0;">%s</%s>',
            $tag,
            $align,
            $weight,
            $valExpr,
            $tag
        );
    }

    /** Compiles multi-line text paragraph block primitive. */
    public function compileTextBlock(TemplateBlock $block): string
    {
        $props = $block->props;
        $source = (string)($props['source'] ?? 'template');
        $align = TemplateBlockSanitizer::sanitizeCssAlign((string)($props['align'] ?? 'left'));
        $fontSize = TemplateBlockSanitizer::sanitizeCssLength((string)($props['font_size'] ?? '9.5pt'), '9.5pt', false);

        $content = match ($source) {
            'field'  => $this->resolveValueExpr(
                (string)($props['field_key'] ?? 'description'),
                (string)($props['format'] ?? 'text')
            ),
            'static' => nl2br(TemplateBlockSanitizer::escapeStaticText((string)($props['content'] ?? ''))),
            default  => HtmlSanitizerService::sanitizeRichText(
                (string)($props['content'] ?? '{{ record.description|default(\'\')|nl2br }}')
            ),
        };

        return sprintf(
            '<div class="template-text-block" style="text-align:%s;font-size:%s;line-height:1.5;margin:8px 0;">'
            . '%s</div>',
            $align,
            $fontSize,
            $content
        );
    }

    /** Compiles labeled text primitive (Label + Value pair). */
    public function compileTextLabeled(TemplateBlock $block): string
    {
        $props = $block->props;
        $label = TemplateBlockSanitizer::escapeStaticText((string)($props['label'] ?? 'Label'));
        $fieldKey = (string)($props['field_key'] ?? 'name');
        $format = (string)($props['format'] ?? 'text');
        $layout = (string)($props['layout'] ?? 'stacked');
        $valExpr = $this->resolveValueExpr($fieldKey, $format);

        if ($layout === 'inline') {
            return sprintf(
                '<div class="template-text-labeled" style="display:flex;align-items:center;gap:8px;margin:4px 0;'
                . 'padding:4px 0;border-bottom:1px solid #e2e8f0;">'
                . '<span style="font-size:8.5pt;color:#64748b;">%s:</span>'
                . '<strong style="font-size:9.5pt;color:#0f172a;">%s</strong></div>',
                $label,
                $valExpr
            );
        }

        return sprintf(
            '<div class="template-text-labeled" style="margin:4px 0;padding:6px;background:#f8fafc;'
            . 'border:1px solid #e2e8f0;border-radius:4px;">'
            . '<div style="font-size:8pt;text-transform:uppercase;color:#64748b;font-weight:600;">%s</div>'
            . '<div style="font-size:10pt;font-weight:bold;color:#0f172a;">%s</div></div>',
            $label,
            $valExpr
        );
    }

    /** Compiles titled container card box primitive. */
    public function compileCardBox(TemplateBlock $block): string
    {
        $props = $block->props;
        $title = TemplateBlockSanitizer::escapeStaticText((string)($props['title'] ?? 'Information Card'));
        $content = HtmlSanitizerService::sanitizeRichText((string)($props['content'] ?? ''));

        return sprintf(
            '<div class="template-card-box" style="margin:8px 0;border:1px solid #cbd5e1;border-radius:6px;'
            . 'background:#ffffff;overflow:hidden;">'
            . '<div style="padding:6px 12px;background:#f1f5f9;border-bottom:1px solid #cbd5e1;'
            . 'font-size:9pt;font-weight:bold;color:#1e293b;text-transform:uppercase;">%s</div>'
            . '<div style="padding:10px 12px;font-size:9pt;color:#334155;">%s</div></div>',
            $title,
            $content !== '' ? $content : '{{ record.details|default(\'\') }}'
        );
    }

    /** Compiles Field Label block. */
    public function compileFieldLabel(TemplateBlock $block): string
    {
        $label = (string)($block->props['label'] ?? $block->props['field_key'] ?? 'Field');
        $fontWeight = TemplateBlockSanitizer::sanitizeCssFontWeight(
            (string)($block->props['font_weight'] ?? 'semibold'),
            'semibold'
        );
        $textCase = TemplateBlockSanitizer::sanitizeCssTextTransform(
            (string)($block->props['text_case'] ?? 'none')
        );
        $color = TemplateBlockSanitizer::sanitizeCssColor((string)($block->props['color'] ?? '#64748b'), '#64748b');
        $fontSize = TemplateBlockSanitizer::sanitizeCssLength(
            (string)($block->props['font_size'] ?? '9pt'),
            '9pt',
            false
        );

        $style = sprintf(
            'font-size:%s;color:%s;font-weight:%s;text-transform:%s;display:block;margin-bottom:2px;',
            $fontSize,
            $color,
            $fontWeight,
            $textCase
        );

        return '<span class="template-field-label" style="' . $style . '">'
            . '{{ field_label(' . TemplateBlockSanitizer::twigStringLiteral($label) . ') }}'
            . '</span>';
    }

    /** Compiles Field Value block. */
    public function compileFieldValue(TemplateBlock $block): string
    {
        $field = TemplateBlockSanitizer::sanitizeDottedIdentifier(
            (string)($block->props['field_key'] ?? 'name'),
            'name'
        );
        $format = (string)($block->props['format'] ?? 'text');
        $currency = TemplateBlockSanitizer::sanitizeCurrency((string)($block->props['currency'] ?? 'PLN'));
        $default = (string)($block->props['default'] ?? '-');
        $fontSize = TemplateBlockSanitizer::sanitizeCssLength(
            (string)($block->props['font_size'] ?? '10pt'),
            '10pt',
            false
        );
        $fontWeight = TemplateBlockSanitizer::sanitizeCssFontWeight(
            (string)($block->props['font_weight'] ?? 'bold'),
            'bold'
        );
        $color = TemplateBlockSanitizer::sanitizeCssColor((string)($block->props['color'] ?? '#1e293b'), '#1e293b');
        $align = TemplateBlockSanitizer::sanitizeCssAlign((string)($block->props['align'] ?? 'left'));
        $prefix = TemplateBlockSanitizer::escapeStaticText((string)($block->props['prefix'] ?? ''));
        $suffix = TemplateBlockSanitizer::escapeStaticText((string)($block->props['suffix'] ?? ''));

        $style = sprintf(
            'font-size:%s;color:%s;font-weight:%s;text-align:%s;display:block;',
            $fontSize,
            $color,
            $fontWeight,
            $align
        );

        $twigExpr = match ($format) {
            'currency' => sprintf(
                'record.%s|format_currency(%s)',
                $field,
                TemplateBlockSanitizer::twigStringLiteral($currency)
            ),
            'date'     => sprintf('record.%s|format_date', $field),
            'datetime' => sprintf('record.%s|format_datetime', $field),
            'badge'    => sprintf('status_badge(record.%s)', $field),
            default    => sprintf('record.%s|default(%s)', $field, TemplateBlockSanitizer::twigStringLiteral($default)),
        };

        return '<div class="template-field-value" style="' . $style . '">'
            . $prefix
            . '{{ ' . $twigExpr . ' }}'
            . $suffix
            . self::DIV_CLOSE;
    }

    public function compileFieldPair(TemplateBlock $block): string
    {
        $label = (string)($block->props['label'] ?? $block->props['field_key'] ?? 'Label');
        $field = TemplateBlockSanitizer::sanitizeDottedIdentifier(
            (string)($block->props['field_key'] ?? 'name'),
            'name'
        );
        $layout = (string)($block->props['layout'] ?? 'stacked');
        $format = (string)($block->props['format'] ?? 'text');
        $default = (string)($block->props['default'] ?? '-');
        $labelLit = TemplateBlockSanitizer::twigStringLiteral($label);

        $valTwig = match ($format) {
            'currency' => sprintf('record.%s|format_currency', $field),
            'date'     => sprintf('record.%s|format_date', $field),
            'datetime' => sprintf('record.%s|format_datetime', $field),
            'badge'    => sprintf('status_badge(record.%s)', $field),
            default    => sprintf('record.%s|default(%s)', $field, TemplateBlockSanitizer::twigStringLiteral($default)),
        };

        if ($layout === 'inline') {
            return '<div class="template-field-pair is-inline" style="margin:4px 0;display:flex;'
                . 'align-items:center;justify-content:space-between;border-bottom:1px dashed #e2e8f0;padding:4px 0;">'
                . '<span style="font-size:9pt;color:#64748b;">{{ field_label(' . $labelLit . ') }}:</span>'
                . '<strong style="font-size:10pt;color:#1e293b;">{{ ' . $valTwig . ' }}</strong>'
                . self::DIV_CLOSE;
        }

        return '<div class="template-field-pair is-stacked" style="margin:6px 0;padding:6px 10px;'
            . 'background:#f8fafc;border:1px solid #e2e8f0;border-radius:4px;">'
            . '<span style="font-size:8pt;text-transform:uppercase;color:#64748b;display:block;margin-bottom:2px;">'
            . '{{ field_label(' . $labelLit . ') }}</span>'
            . '<strong style="font-size:10pt;color:#1e293b;">{{ ' . $valTwig . ' }}</strong>'
            . self::DIV_CLOSE;
    }

    public function compileKeyValueGrid(TemplateBlock $block): string
    {
        $items = isset($block->props['items']) && is_array($block->props['items'])
            ? $block->props['items']
            : [
                ['label' => 'Document Number', 'value' => self::DEFAULT_RECORD_ID_OR_PREFIX],
                ['label' => 'Issue Date', 'value' => '{{ context.today|format_date }}'],
            ];

        $html = '<table style="width:100%;border-collapse:collapse;margin:12px 0;"><tr>';
        $colCount = 0;
        foreach ($items as $item) {
            $label = TemplateBlockSanitizer::escapeStaticText((string)($item['label'] ?? ''));
            $val = HtmlSanitizerService::sanitizeRichText((string)($item['value'] ?? ''));
            $html .= '<td style="width:50%;padding:6px 12px;border:1px solid #e2e8f0;background:#f8fafc;">'
                . '<span style="font-size:8pt;text-transform:uppercase;color:#64748b;'
                . 'display:block;">' . $label . '</span>'
                . '<strong style="font-size:10pt;color:#1e293b;">' . $val . '</strong>'
                . '</td>';
            $colCount++;
            if ($colCount % 2 === 0) {
                $html .= '</tr><tr>';
            }
        }
        $html .= '</tr></table>';

        return $html;
    }

    public function compileRichTextBox(TemplateBlock $block): string
    {
        $content = HtmlSanitizerService::sanitizeRichText(
            (string)($block->props['content'] ?? '<p>Paragraph content...</p>')
        );
        return '<div class="template-rich-text" style="margin:10px 0;line-height:1.6;">' . $content . self::DIV_CLOSE;
    }

    public function compileCtaButton(TemplateBlock $block): string
    {
        $rawUrl = array_key_exists('url', $block->props) ? (string)$block->props['url'] : null;
        $url = TemplateBlockSanitizer::sanitizeCtaUrl($rawUrl);
        $label = TemplateBlockSanitizer::escapeStaticText((string)($block->props['label'] ?? 'View details'));

        return '<div style="text-align:center;margin:24px 0;">'
            . '<a href="' . $url . '" style="background:#2563eb;color:#ffffff;text-decoration:none;'
            . 'padding:12px 28px;border-radius:6px;font-weight:bold;display:inline-block;">'
            . $label . '</a></div>';
    }

    public function compileDividerSpacer(TemplateBlock $block): string
    {
        $props = $block->props;
        $kind = (string)($props['divider_type'] ?? 'line');
        if ($kind === 'spacer') {
            $height = TemplateBlockSanitizer::sanitizeCssLength((string)($props['height'] ?? '20px'), '20px', false);
            return sprintf('<div class="template-spacer" style="height:%s;width:100%%;"></div>', $height);
        }

        return '<hr class="template-divider" style="border:0;border-top:1px solid #cbd5e1;margin:12px 0;" />';
    }

    /** @param callable(TemplateBlock): string $nodeCompiler */
    public function compileConditionalWrapper(TemplateBlock $block, callable $nodeCompiler): string
    {
        $condition = $this->sanitizeTwigCondition((string)($block->props['condition'] ?? 'true'));
        $childHtml = '';
        foreach ($block->children as $child) {
            $childHtml .= $nodeCompiler($child) . "\n";
        }

        return sprintf("{%% if %s %%}\n%s{%% endif %%}", $condition, $childHtml);
    }

    public function resolveValueExpr(string $fieldKey, string $format): string
    {
        $safeKey = TemplateBlockSanitizer::sanitizeDottedIdentifier($fieldKey, 'id');

        return match ($format) {
            'currency' => sprintf('{{ record.%s|format_currency }}', $safeKey),
            'date'     => sprintf('{{ record.%s|format_date }}', $safeKey),
            'datetime' => sprintf('{{ record.%s|format_datetime }}', $safeKey),
            'badge'    => sprintf('{{ status_badge(record.%s) }}', $safeKey),
            default    => sprintf('{{ record.%s|default(\'\')|e }}', $safeKey),
        };
    }

    private function sanitizeTwigCondition(string $condition): string
    {
        $clean = trim($condition);
        if ($clean === '') {
            return 'true';
        }

        $hasBreakout = str_contains($clean, '%}')
            || str_contains($clean, '{%')
            || str_contains($clean, '{{')
            || str_contains($clean, '}}')
            || str_contains($clean, '{#')
            || str_contains($clean, '#{')
            || preg_match('/^[a-zA-Z0-9_.\s><=!&|()+\-*\/%\'":,?]+$/', $clean) !== 1;

        return $hasBreakout ? 'false' : $clean;
    }
}
