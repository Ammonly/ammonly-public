<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Universal MIME and Character Set Decoder Contract.
 *
 * Handles RFC 2047 encoded-word headers, transfer encodings, and conversions to standard UTF-8.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Contract
 */
interface MimeDecoderInterface
{
    /**
     * Decodes RFC 2047 MIME encoded-word header (e.g. =?UTF-8?B?...?= or =?ISO-8859-2?Q?...?=).
     *
     * @param string $rawHeader Raw email header string.
     * @return string Normalized UTF-8 string.
     */
    public function decodeHeader(string $rawHeader): string;

    /**
     * Converts content from source character encoding to standard UTF-8.
     *
     * @param string $content Raw text bytes.
     * @param string $charset Source charset (e.g. Windows-1250, ISO-8859-2).
     * @return string UTF-8 string.
     */
    public function convertToUtf8(string $content, string $charset): string;

    /**
     * Decodes content transfer encoding (base64, quoted-printable, 7bit, 8bit).
     *
     * @param string $content          Payload.
     * @param string $transferEncoding Transfer encoding header.
     * @return string Decoded payload.
     */
    public function decodeTransferEncoding(string $content, string $transferEncoding): string;
}
