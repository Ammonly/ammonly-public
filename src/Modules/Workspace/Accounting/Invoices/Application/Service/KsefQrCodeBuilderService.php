<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\KsefIssueMode;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security\KsefCryptographyService;
use DateTimeImmutable;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Generates KSeF 2.0 compliant vector SVG QR Code I (Verification / OFFLINE) and QR Code II (CERTYFIKAT).
 *
 * Uses Endroid\QrCode SvgWriter so output renders cleanly in Chromium headless PDF mode with --disable-javascript.
 */
final readonly class KsefQrCodeBuilderService
{
    public function __construct(
        private KsefCryptographyService $crypto = new KsefCryptographyService(),
    ) {
    }

    /**
     * Builds structured QR metadata (URLs, captions, inline SVGs) according to invoice KSeF state.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $qrOptions Keys: qr_base_url, xml_sha256_base64url, offline_private_key_pem,
     *                                        offline_cert_serial, locale.
     * @return list<array{code_type: string, url: string, caption: string, svg: string}>
     */
    public function buildQrSpecs(array $invoice, array $qrOptions = []): array
    {
        $qrBaseUrl = rtrim(trim((string) ($qrOptions['qr_base_url'] ?? '')), '/');
        $hashB64Url = $this->resolveXmlHashBase64Url($invoice, $qrOptions);
        $sellerNip = $this->extractSellerNip($invoice);
        if ($qrBaseUrl === '' || $hashB64Url === '' || $sellerNip === '') {
            return [];
        }

        $formattedIssueDate = $this->formatIssueDateDdMmYyyy((string) ($invoice['issue_date'] ?? ''));
        $qr1Url = sprintf('%s/invoice/%s/%s/%s', $qrBaseUrl, $sellerNip, $formattedIssueDate, $hashB64Url);
        $ksefNumber = trim((string) ($invoice['ksef_number'] ?? ''));

        if ($ksefNumber !== '') {
            return [[
                'code_type' => 'qr_i_online',
                'url' => $qr1Url,
                'caption' => $ksefNumber,
                'svg' => $this->generateInlineSvg($qr1Url),
            ]];
        }

        return $this->buildOfflineQrSpecs($invoice, $qrOptions, $qrBaseUrl, $sellerNip, $hashB64Url, $qr1Url);
    }

    /**
     * Renders an accessible HTML container with inline vector SVG QR code(s) and statutory captions.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $qrOptions
     */
    public function renderQrBlockHtml(array $invoice, array $qrOptions = []): string
    {
        $specs = $this->buildQrSpecs($invoice, $qrOptions);
        if ($specs === []) {
            return '';
        }

        $cards = '';
        foreach ($specs as $spec) {
            $safeCaption = htmlspecialchars($spec['caption'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeType = htmlspecialchars($spec['code_type'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $cards .= sprintf(
                '<figure class="ksef-qr-item" data-qr-type="%s">'
                . '<div class="ksef-qr-svg">%s</div>'
                . '<figcaption class="ksef-qr-caption">%s</figcaption>'
                . '</figure>',
                $safeType,
                $spec['svg'],
                $safeCaption
            );
        }

        return '<section class="ksef-qr-verification-block" aria-label="KSeF Verification Codes">'
            . $cards . '</section>';
    }

    public function generateInlineSvg(string $payload, int $size = 132): string
    {
        $qrCode = new QrCode(
            data: $payload,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $size,
            margin: 4,
        );
        $writer = new SvgWriter();
        $rawSvg = $writer->write($qrCode)->getString();

        return (string) preg_replace('/<\?xml[^>]*\?>\s*/i', '', $rawSvg);
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $qrOptions
     * @return list<array{code_type: string, url: string, caption: string, svg: string}>
     */
    private function buildOfflineQrSpecs(
        array $invoice,
        array $qrOptions,
        string $qrBaseUrl,
        string $sellerNip,
        string $hashB64Url,
        string $qr1Url,
    ): array {
        $mode = KsefIssueMode::tryFrom((string) ($invoice['ksef_issue_mode'] ?? 'outside_ksef'))
            ?? KsefIssueMode::OutsideKsef;
        if (!$mode->requiresOfflineDualQr()) {
            return [];
        }

        $locale = (string) ($qrOptions['locale'] ?? 'pl');
        $offlineCaption = InvoiceTranslationResolver::translate('ksef_qr_offline_caption', 'OFFLINE', $locale);
        $codes = [[
            'code_type' => 'qr_i_offline',
            'url' => $qr1Url,
            'caption' => $offlineCaption,
            'svg' => $this->generateInlineSvg($qr1Url),
        ]];

        $certSerial = trim((string) ($qrOptions['offline_cert_serial'] ?? ''));
        $privKeyPem = trim((string) ($qrOptions['offline_private_key_pem'] ?? ''));
        if ($certSerial !== '' && $privKeyPem !== '') {
            $rawCtxType = trim((string) ($qrOptions['context_type'] ?? 'Nip'));
            $ctxType = in_array($rawCtxType, ['Nip', 'InternalId', 'NipVatUe'], true) ? $rawCtxType : 'Nip';
            $rawCtxVal = trim((string) ($qrOptions['context_value'] ?? ''));
            $ctxValue = $rawCtxVal !== '' && preg_match('/^[A-Za-z0-9-]{2,32}$/', $rawCtxVal) === 1
                ? $rawCtxVal
                : $sellerNip;
            $hostAndPath = (string) preg_replace('#^https?://#i', '', $qrBaseUrl);
            $unsignedPath = sprintf(
                '%s/certificate/%s/%s/%s/%s/%s',
                $hostAndPath,
                $ctxType,
                $ctxValue,
                $sellerNip,
                $certSerial,
                $hashB64Url
            );
            $signature = $this->crypto->signQrVerificationPayload($unsignedPath, $privKeyPem);
            $qr2Url = sprintf(
                '%s/certificate/%s/%s/%s/%s/%s/%s',
                $qrBaseUrl,
                $ctxType,
                $ctxValue,
                $sellerNip,
                $certSerial,
                $hashB64Url,
                $signature
            );
            $certCaption = InvoiceTranslationResolver::translate('ksef_qr_certificate_caption', 'CERTIFICATE', $locale);
            $codes[] = [
                'code_type' => 'qr_ii_certificate',
                'url' => $qr2Url,
                'caption' => $certCaption,
                'svg' => $this->generateInlineSvg($qr2Url),
            ];
        }

        return $codes;
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $qrOptions
     */
    private function resolveXmlHashBase64Url(array $invoice, array $qrOptions): string
    {
        $hashB64Url = trim((string) ($qrOptions['xml_sha256_base64url'] ?? ''));
        if ($hashB64Url === '' && !empty($invoice['ksef_xml_sha256'])) {
            $rawBin = hex2bin((string) $invoice['ksef_xml_sha256']);
            return $rawBin !== false ? $this->crypto->base64UrlEncode($rawBin) : '';
        }

        return $hashB64Url;
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function extractSellerNip(array $invoice): string
    {
        if (!empty($invoice['seller_nip'])) {
            return (string) preg_replace('/\D/', '', (string) $invoice['seller_nip']);
        }
        $rawSeller = $invoice['seller_snapshot_json'] ?? ($invoice['seller'] ?? []);
        $decoded = is_string($rawSeller) ? json_decode($rawSeller, true) : $rawSeller;
        $nip = is_array($decoded) ? (string) ($decoded['nip'] ?? '') : '';

        return (string) preg_replace('/\D/', '', $nip);
    }

    private function formatIssueDateDdMmYyyy(string $isoDate): string
    {
        try {
            return (new DateTimeImmutable($isoDate !== '' ? $isoDate : 'now'))->format('d-m-Y');
        } catch (\Exception) {
            return date('d-m-Y');
        }
    }
}
