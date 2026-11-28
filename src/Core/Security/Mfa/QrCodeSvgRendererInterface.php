<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for Local Vector SVG QR Code Renderer.
 *
 * Generates local, self-contained SVG QR codes without external CDN dependencies,
 * adhering to strict Content-Security-Policy (CSP) and OWASP ASVS guidelines.
 *
 * @package App\Core\Security\Mfa
 */
interface QrCodeSvgRendererInterface
{
    /**
     * Renders payload into an inline SVG QR code markup.
     *
     * @param string $payload Data payload to encode (e.g. otpauth URI).
     * @param int $pixelSize Target display width and height in pixels (default 240).
     * @param string $foregroundColor Hex or CSS color for modules (default #000000).
     * @param string $backgroundColor Hex or CSS color for background (default #ffffff).
     * @return string Valid SVG markup.
     */
    public function renderSvg(
        string $payload,
        int $pixelSize = 240,
        string $foregroundColor = '#000000',
        string $backgroundColor = '#ffffff'
    ): string;

    /**
     * Generates a base64-encoded Data URL of the SVG QR code for direct HTML img src embedding.
     *
     * @param string $payload Data payload to encode.
     * @param int $pixelSize Target display size.
     * @return string data:image/svg+xml;base64,... URI.
     */
    public function renderDataUri(string $payload, int $pixelSize = 240): string;
}
