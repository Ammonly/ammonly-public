<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Application\Service\QrCodeGeneratorService;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Shared\Http\SafeUriParser;

/**
 * Renders scannable QR codes, Code 128B barcodes, EPC/ZBP bank transfer blocks,
 * and document verification badges without hardcoded localhost fallbacks.
 */
final readonly class TemplateCodeRenderer
{
    /**
     * @param (callable(float|int|string|null, string): string)|null $currencyFormatter Optional formatter.
     */
    public function __construct(private mixed $currencyFormatter = null)
    {
    }

    /**
     * Generates a scannable vector SVG QR Code representation using `QrCodeGeneratorService`.
     */
    public function qrCode(string $data, int $size = 120): string
    {
        $clampedSize = max(32, min(512, $size));
        $innerSize = max(24, $clampedSize - 8);
        $safeData = htmlspecialchars($data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $payload = trim($data) !== '' ? $data : '-';
        $rawSvg = QrCodeGeneratorService::generateSvg($payload, $innerSize, 2);
        $inlineSvg = trim((string) preg_replace('/^<\?xml[^>]*\?>\s*/i', '', $rawSvg));

        return sprintf(
            '<div class="template-qr-box" style="display:inline-block;width:%dpx;height:%dpx;padding:4px;'
            . 'background:#ffffff;border:1px solid #e2e8f0;border-radius:4px;" title="%s">%s</div>',
            $clampedSize,
            $clampedSize,
            $safeData,
            $inlineSvg
        );
    }

    /**
     * Generates a scannable Code 128B vector SVG barcode representation.
     */
    public function barcode(string $code, string $type = 'C128'): string
    {
        $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeType = htmlspecialchars($type, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $svg = Code128SvgEncoder::renderSvg($code);

        return sprintf(
            '<div class="template-barcode-box" data-barcode-type="%s" style="display:inline-block;text-align:center;">'
            . '%s'
            . '<div style="font-family:monospace;font-size:8pt;color:#334155;letter-spacing:2px;">%s</div></div>',
            $safeType,
            $svg,
            $safeCode
        );
    }

    /**
     * Generates Polish standard ZBP / EPC-QR bank transfer barcode snippet with details.
     */
    public function bankTransferQr(
        string $account,
        string $recipient,
        float|int|string $amount,
        string $title,
        string $currency = ''
    ): string {
        $cleanAccount = preg_replace('/[^0-9A-Za-z]/', '', $account) ?? '';
        $amountFloat = is_numeric($amount) ? (float)$amount : 0.0;
        $amountInGrosze = (int)round($amountFloat * 100);

        $qrPayload = sprintf(
            '||%s|%06d|%s|%s|||',
            $cleanAccount,
            $amountInGrosze,
            mb_substr(trim($recipient), 0, 70),
            mb_substr(trim($title), 0, 140)
        );

        $safeAccount = htmlspecialchars(chunk_split($cleanAccount, 4, ' '), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeRecipient = htmlspecialchars($recipient, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $formattedAmount = htmlspecialchars(
            $this->formatCurrency($amountFloat, $currency),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );

        return sprintf(
            '<div class="bank-transfer-qr-box" style="border:1px solid #cbd5e1;background:#f8fafc;'
            . 'border-radius:6px;padding:12px;margin:12px 0;width:100%%;box-sizing:border-box;'
            . 'page-break-inside:avoid;">'
            . '<table style="width:100%%;border-collapse:collapse;"><tr>'
            . '<td style="width:110px;vertical-align:top;padding-right:12px;">'
            . '%s</td>'
            . '<td style="vertical-align:top;font-size:9pt;line-height:1.4;color:#1e293b;">'
            . '<strong style="font-size:10pt;color:#0f172a;display:block;margin-bottom:4px;">'
            . 'Fast Payment QR Code</strong>'
            . '<div><span style="color:#64748b;">Account:</span> <strong>%s</strong></div>'
            . '<div><span style="color:#64748b;">Recipient:</span> %s</div>'
            . '<div><span style="color:#64748b;">Title:</span> %s</div>'
            . '<div><span style="color:#64748b;">Amount:</span> <strong style="color:#2563eb;">%s</strong></div>'
            . '</td></tr></table></div>',
            $this->qrCode($qrPayload, 100),
            $safeAccount,
            $safeRecipient,
            $safeTitle,
            $formattedAmount
        );
    }

    /**
     * Generates a digital verification badge with cryptographic SHA-256 hash.
     */
    public function verificationBadge(string $hash, ?string $baseUrl = null): string
    {
        $resolvedBase = ($baseUrl !== null && trim($baseUrl) !== '')
            ? trim($baseUrl)
            : AppUrlResolver::resolveBaseUrl(null, false);
        $root = $this->sanitizeVerificationBaseUrl($resolvedBase);
        $verifyUrl = ($root !== '' ? rtrim($root, '/') : '') . '/verify/' . rawurlencode($hash);
        $safeHash = htmlspecialchars($hash, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $shortHash = mb_substr($safeHash, 0, 16) . '...';

        return sprintf(
            '<div class="pdf-verification-badge" style="border:1px solid #10b981;background:#ecfdf5;'
            . 'border-radius:6px;padding:8px 12px;margin:12px 0;display:inline-block;font-size:8.5pt;'
            . 'page-break-inside:avoid;">'
            . '<table style="border-collapse:collapse;"><tr>'
            . '<td style="vertical-align:middle;padding-right:10px;">%s</td>'
            . '<td style="vertical-align:middle;line-height:1.3;color:#065f46;">'
            . '<strong style="color:#047857;font-size:9pt;display:block;">'
            . 'Document Authenticity Certificate</strong>'
            . '<div>SHA-256: <code style="background:#d1fae5;padding:1px 4px;border-radius:3px;">%s</code></div>'
            . '<div style="margin-top:2px;"><a href="%s" style="color:#059669;text-decoration:none;'
            . 'font-weight:600;">Verify online &rarr;</a></div>'
            . '</td></tr></table></div>',
            $this->qrCode($verifyUrl, 54),
            $shortHash,
            htmlspecialchars($verifyUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        );
    }

    private function sanitizeVerificationBaseUrl(string $candidate): string
    {
        $trimmed = trim($candidate);
        if ($trimmed === '' || preg_match('/[\x00\r\n]/', $trimmed) === 1) {
            return '';
        }
        $parsed = SafeUriParser::parse($trimmed);
        $scheme = $parsed?->scheme !== null ? strtolower($parsed->scheme) : '';
        $host = $parsed !== null ? $parsed->host : '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return '';
        }

        return $trimmed;
    }

    private function formatCurrency(float|int|string|null $amount, string $currency): string
    {
        $effectiveCurrency = trim($currency) !== ''
            ? trim($currency)
            : DefaultCurrencyResolver::resolveBootstrapDefault('');
        if ($this->currencyFormatter !== null) {
            return ($this->currencyFormatter)($amount, $effectiveCurrency);
        }

        $val = is_numeric($amount) ? (float) $amount : 0.0;
        $formatted = number_format($val, 2, ',', ' ');

        return $effectiveCurrency !== '' ? ($formatted . ' ' . $effectiveCurrency) : $formatted;
    }
}
