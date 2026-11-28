<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\SvgWriter;

/**
 * Enterprise Vector & Raster QR Code Generator Service.
 *
 * Employs endroid/qr-code and bacon/bacon-qr-code to generate pure inline vector SVG
 * and PNG Data URIs without any external third-party web service requests.
 *
 * @package App\Core\Format\Application\Service
 */
final readonly class QrCodeGeneratorService
{
    /**
     * Generates pure inline vector SVG markup for high-DPI displays and PDF documents.
     *
     * @param string $data   Payload text, URI, or payment standard payload.
     * @param int    $size   Target bounding box size in pixels (default 200).
     * @param int    $margin Padding margin in pixels (default 10).
     * @return string Valid XML SVG markup.
     */
    public static function generateSvg(string $data, int $size = 200, int $margin = 10): string
    {
        if (trim($data) === '') {
            return '';
        }

        $builder = new Builder(
            writer: new SvgWriter(),
            data: $data,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $size,
            margin: $margin,
            roundBlockSizeMode: RoundBlockSizeMode::Margin
        );

        return $builder->build()->getString();
    }

    /**
     * Generates base64-encoded Data URI (data:image/svg+xml;base64,...) ready for img src.
     *
     * @param string $data   Payload text or URI.
     * @param int    $size   Size in pixels.
     * @param int    $margin Margin in pixels.
     * @return string Data URI string.
     */
    public static function generateDataUri(string $data, int $size = 200, int $margin = 10): string
    {
        if (trim($data) === '') {
            return '';
        }

        $builder = new Builder(
            writer: new SvgWriter(),
            data: $data,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $size,
            margin: $margin,
            roundBlockSizeMode: RoundBlockSizeMode::Margin
        );

        return $builder->build()->getDataUri();
    }

    /**
     * Generates raster PNG Data URI when PNG format is strictly required by older renderers.
     *
     * @param string $data Payload text.
     * @param int    $size Size in pixels.
     * @return string PNG Data URI string.
     */
    public static function generatePngDataUri(string $data, int $size = 200): string
    {
        if (trim($data) === '') {
            return '';
        }

        $builder = new Builder(
            writer: new PngWriter(),
            data: $data,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $size,
            margin: 10,
            roundBlockSizeMode: RoundBlockSizeMode::Margin
        );

        return $builder->build()->getDataUri();
    }

    /**
     * Builds standardized RFC 6238 TOTP pairing URI for mobile authenticators.
     *
     * @param string $issuer    Issuer label (e.g. 'Ammonly').
     * @param string $userEmail User account identifier.
     * @param string $secretKey Base32 TOTP secret.
     * @return string Complete otpauth:// URI.
     */
    public static function buildTotpUri(string $issuer, string $userEmail, string $secretKey): string
    {
        $encodedIssuer = rawurlencode($issuer);
        $encodedAccount = rawurlencode($userEmail);

        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
            $encodedIssuer,
            $encodedAccount,
            trim($secretKey),
            $encodedIssuer
        );
    }
}
