<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\BlockCompiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Template\Domain\Model\TemplateBlock;
use Closure;

/**
 * Media, brand header, QR/barcode, and signature block compiler.
 *
 * @package App\Core\Template\Application\Service\BlockCompiler
 */
final class TemplateMediaBlockCompiler
{
    private const string DEFAULT_RECORD_ID_OR_PREFIX = '{{ record.prefix_number|default(record.id) }}';
    private const string DIV_CLOSE = '</div>';

    public function __construct(private readonly ?Closure $dnsResolver = null)
    {
    }

    /** Compiles Brand Header block. */
    public function compileBrandHeader(TemplateBlock $block): string
    {
        $title = TemplateBlockSanitizer::escapeStaticText((string)($block->props['title'] ?? 'COMMERCIAL DOCUMENT'));
        $subtitle = isset($block->props['subtitle'])
            ? TemplateBlockSanitizer::escapeStaticText((string)$block->props['subtitle'])
            : self::DEFAULT_RECORD_ID_OR_PREFIX;

        return '<table style="width:100%;border-bottom:2px solid #0f172a;padding-bottom:12px;margin-bottom:16px;">'
            . '<tr><td style="vertical-align:middle;">{{ company_logo(160, 50) }}</td>'
            . '<td style="text-align:right;vertical-align:middle;">'
            . '<h2 style="margin:0;font-size:16pt;color:#0f172a;">' . $title . '</h2>'
            . '<p style="margin:4px 0 0 0;font-size:10pt;color:#64748b;">' . $subtitle . '</p>'
            . '</td></tr></table>';
    }

    /** Compiles image or logo block primitive. */
    public function compileImageBox(TemplateBlock $block): string
    {
        $props = $block->props;
        $source = (string)($props['source'] ?? 'logo');
        $rawWidth = trim((string)($props['width'] ?? '180px'));
        $normalizedWidth = preg_match('/^\d+$/', $rawWidth) === 1 ? ($rawWidth . 'px') : $rawWidth;
        $width = TemplateBlockSanitizer::sanitizeCssLength($normalizedWidth, '180px', false);
        $align = TemplateBlockSanitizer::sanitizeCssAlign((string)($props['align'] ?? 'left'), 'left');

        if ($source === 'logo') {
            $numericWidth = (int) $width;
            return sprintf(
                '<div style="text-align:%s;margin:8px 0;">{{ company_logo(%d, 60) }}</div>',
                $align,
                $numericWidth > 0 ? $numericWidth : 180
            );
        }

        $rawUrl = (string)($props['url'] ?? '');
        $safeUrl = $this->sanitizeImageUrl($rawUrl);
        $url = TemplateBlockSanitizer::escapeStaticText($safeUrl);

        return sprintf(
            '<div class="template-image-box" style="text-align:%s;margin:8px 0;">'
            . '<img src="%s" style="max-width:%s;height:auto;" alt="Document Image" /></div>',
            $align,
            $url !== '' ? $url : '{{ record.image_url|default(\'\')|safe_media_url }}',
            $width
        );
    }

    private function sanitizeImageUrl(string $url): string
    {
        $trimmed = trim($url);
        if (
            $trimmed === ''
            || preg_match('/[\x00\r\n]/', $trimmed) === 1
            || str_contains($trimmed, '{{')
            || str_contains($trimmed, '{%')
        ) {
            return '';
        }
        if ($this->isSafeRelativeImagePath($trimmed)) {
            return $trimmed;
        }

        $lower = strtolower($trimmed);
        $isHttp = str_starts_with($lower, 'https://') || str_starts_with($lower, 'http://');

        return ($isHttp && SsrfGuard::isUrlSafe($trimmed, false, $this->dnsResolver)) ? $trimmed : '';
    }

    private function isSafeRelativeImagePath(string $path): bool
    {
        return str_starts_with($path, '/')
            && !str_starts_with($path, '//')
            && !str_contains($path, '..')
            && !str_contains($path, '\\');
    }

    /** Compiles QR code or barcode primitive. */
    public function compileBarcodeQr(TemplateBlock $block): string
    {
        $props = $block->props;
        $codeType = (string)($props['code_type'] ?? 'qr');
        $fieldKey = TemplateBlockSanitizer::sanitizeDottedIdentifier(
            (string)($props['field_key'] ?? 'prefix_number'),
            'prefix_number'
        );
        $caption = TemplateBlockSanitizer::escapeStaticText((string)($props['caption'] ?? ''));

        if ($codeType === 'barcode') {
            return sprintf(
                '<div class="template-code-box" style="text-align:center;margin:8px 0;">'
                . '{{ barcode(record.%s|default(\'12345678\')) }}'
                . ($caption !== '' ? sprintf('<div style="font-size:7.5pt;color:#64748b;">%s</div>', $caption) : '')
                . self::DIV_CLOSE,
                $fieldKey
            );
        }

        return sprintf(
            '<div class="template-code-box" style="text-align:center;margin:8px 0;">'
            . '{{ qr_code(record.%s|default(\'\'), 110) }}'
            . ($caption !== '' ? sprintf('<div style="font-size:7.5pt;color:#64748b;">%s</div>', $caption) : '')
            . self::DIV_CLOSE,
            $fieldKey
        );
    }

    /** Compiles Bank Transfer QR Code block with real Twig variable bindings. */
    public function compileBankTransferQrBox(TemplateBlock $block): string
    {
        $accountExpr = TemplateBlockSanitizer::resolveTwigArgOrDefault(
            $block->props['account'] ?? null,
            "record.bank_account|default(system.bank_account|default(''))"
        );
        $recipientExpr = TemplateBlockSanitizer::resolveTwigArgOrDefault(
            $block->props['recipient'] ?? null,
            "system.company_name|default('')"
        );
        $amountExpr = TemplateBlockSanitizer::resolveTwigArgOrDefault(
            $block->props['amount'] ?? null,
            'record.amount_gross|default(0)'
        );
        $titleExpr = TemplateBlockSanitizer::resolveTwigArgOrDefault(
            $block->props['title'] ?? null,
            "record.prefix_number|default(record.id|default(''))"
        );

        return sprintf(
            '{{ bank_transfer_qr(%s, %s, %s, %s) }}',
            $accountExpr,
            $recipientExpr,
            $amountExpr,
            $titleExpr
        );
    }

    /** Compiles Vector Sparkline Chart block. */
    public function compileChartSparklineBlock(TemplateBlock $block): string
    {
        $type = TemplateBlockSanitizer::sanitizeSparklineType((string)($block->props['type'] ?? 'bar'));
        $width = max(40, min(600, (int)($block->props['width'] ?? 140)));
        $height = max(16, min(200, (int)($block->props['height'] ?? 32)));
        $color = TemplateBlockSanitizer::sanitizeCssColor((string)($block->props['color'] ?? '#2563eb'), '#2563eb');

        return sprintf(
            '<div style="margin:12px 0;">{{ chart_sparkline([15, 25, 40, 32, 55, 68, 85], %s, %d, %d, %s) }}</div>',
            TemplateBlockSanitizer::twigStringLiteral($type),
            $width,
            $height,
            TemplateBlockSanitizer::twigStringLiteral($color)
        );
    }

    /** Compiles Digital Document Verification Badge block. */
    public function compileVerificationBadgeBlock(TemplateBlock $block): string
    {
        $rawHash = (string)($block->props['default_hash'] ?? '00000000000000000000000000000000');
        $cleanHash = preg_match('/^[a-zA-Z0-9_-]{4,128}$/', trim($rawHash)) === 1
            ? trim($rawHash)
            : '00000000000000000000000000000000';

        return sprintf(
            '{{ verification_badge(record.verification_hash|default(%s)) }}',
            TemplateBlockSanitizer::twigStringLiteral($cleanHash)
        );
    }

    /** Compiles Signature block. */
    public function compileSignatureBlock(TemplateBlock $block): string
    {
        $issuer = TemplateBlockSanitizer::escapeStaticText(
            (string)($block->props['issuer_label'] ?? 'Issuer signature')
        );
        $recipientSig = TemplateBlockSanitizer::escapeStaticText(
            (string)($block->props['user_label'] ?? 'Recipient signature')
        );

        return '<table style="width:100%;margin-top:40px;border-collapse:collapse;">'
            . '<tr>'
            . '<td style="width:45%;text-align:center;vertical-align:bottom;">'
            . '<div style="border-bottom:1px solid #94a3b8;padding-bottom:60px;"></div>'
            . '<span style="font-size:9pt;color:#64748b;">' . $issuer . '</span>'
            . '</td>'
            . '<td style="width:10%;"></td>'
            . '<td style="width:45%;text-align:center;vertical-align:bottom;">'
            . '<div style="border-bottom:1px solid #94a3b8;padding-bottom:60px;"></div>'
            . '<span style="font-size:9pt;color:#64748b;">' . $recipientSig . '</span>'
            . '</td>'
            . '</tr></table>';
    }

    /** Compiles formal signature boxes primitive. */
    public function compileSignaturesBox(TemplateBlock $block): string
    {
        $props = $block->props;
        $left = TemplateBlockSanitizer::escapeStaticText((string)($props['left_party'] ?? 'Document Issuer'));
        $right = TemplateBlockSanitizer::escapeStaticText((string)($props['right_party'] ?? 'Document Recipient'));

        return sprintf(
            '<div class="template-signatures-box" style="display:flex;justify-content:space-between;margin:24px 0;'
            . 'padding-top:16px;width:100%%;">'
            . '<div style="width:45%%;text-align:center;">'
            . '<div style="border-top:1px dashed #94a3b8;padding-top:6px;font-size:8pt;color:#64748b;">%s</div></div>'
            . '<div style="width:45%%;text-align:center;">'
            . '<div style="border-top:1px dashed #94a3b8;padding-top:6px;font-size:8pt;color:#64748b;">%s</div></div>'
            . self::DIV_CLOSE,
            $left,
            $right
        );
    }
}
