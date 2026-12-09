<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Comments\Domain\Exception\CommentAttachmentException;
use App\Shared\Infrastructure\Filesystem\SafeFile;
use finfo;

/**
 * Strict magic-byte MIME-to-extension allowlist validator for comment file uploads.
 *
 * Rejects disguised SVG, HTML, XHTML, PHP, shell, and executable polyglots renamed to allowed
 * extensions such as `.jpg`, `.png`, `.pdf`, or `.txt`.
 *
 * @package App\Modules\Comments\Application\Service
 */
final readonly class CommentFileValidatorService
{
    private const array FORBIDDEN_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'html', 'htm', 'xhtml',
        'js', 'mjs', 'cjs', 'exe', 'dll', 'so', 'sh', 'bash', 'bat', 'cmd', 'com', 'msi',
    ];

    private const array FORBIDDEN_MIMES = [
        'text/html',
        'application/xhtml+xml',
        'text/x-php',
        'application/x-httpd-php',
        'application/x-php',
        'text/x-shellscript',
        'application/x-sh',
        'application/x-executable',
        'application/x-dosexec',
        'application/x-sharedlib',
        'application/javascript',
        'text/javascript',
        'application/x-javascript',
        'text/x-perl',
        'text/x-python',
    ];

    private const string MIME_TEXT_PLAIN = 'text/plain';
    private const string MIME_CDFV2 = 'application/cdfv2';
    private const string MIME_OCTET_STREAM = 'application/octet-stream';
    private const string MIME_ZIP = 'application/zip';

    private const array EXTENSION_MIME_ALLOWLIST = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'gif'  => ['image/gif'],
        'webp' => ['image/webp'],
        'svg'  => ['image/svg+xml', 'text/xml', 'application/xml', self::MIME_TEXT_PLAIN],
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', self::MIME_CDFV2, self::MIME_OCTET_STREAM],
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            self::MIME_ZIP,
        ],
        'xls'  => ['application/vnd.ms-excel', self::MIME_CDFV2, self::MIME_OCTET_STREAM],
        'xlsx' => [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            self::MIME_ZIP,
        ],
        'ppt'  => ['application/vnd.ms-powerpoint', self::MIME_CDFV2, self::MIME_OCTET_STREAM],
        'pptx' => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            self::MIME_ZIP,
        ],
        'odt'  => ['application/vnd.oasis.opendocument.text', self::MIME_ZIP],
        'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', self::MIME_ZIP],
        'txt'  => [self::MIME_TEXT_PLAIN],
        'csv'  => [self::MIME_TEXT_PLAIN, 'text/csv', 'application/csv'],
        'zip'  => [self::MIME_ZIP, 'application/x-zip-compressed'],
        '7z'   => ['application/x-7z-compressed'],
    ];

    private const array ACTIVE_MARKUP_MARKERS = [
        '<?php',
        '<?=',
        '<!doctype html',
        '<html',
        '<script',
        '<svg',
    ];

    /**
     * Validates size, extension allowlist, magic bytes, and extension-to-MIME parity.
     *
     * @param list<string> $allowedExtensions Allowed lowercase extensions from runtime settings.
     * @return string Detected safe MIME type (or empty string when no content path/bytes supplied).
     * @throws CommentAttachmentException If any validation constraint fails.
     */
    public function validate(
        string $fileName,
        int $fileSize,
        int $maxFileSizeMb,
        array $allowedExtensions,
        ?string $tmpPath = null,
        ?string $rawContent = null
    ): string {
        $maxBytes = $maxFileSizeMb * 1048576;
        if ($fileSize > $maxBytes || $fileSize <= 0) {
            throw CommentAttachmentException::forExceededSize($fileSize, $maxFileSizeMb);
        }

        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (
            $ext === ''
            || in_array($ext, self::FORBIDDEN_EXTENSIONS, true)
            || !in_array($ext, $allowedExtensions, true)
            || !isset(self::EXTENSION_MIME_ALLOWLIST[$ext])
        ) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }

        if ($rawContent !== null) {
            return $this->validateBytesContent($rawContent, $ext);
        }

        if ($tmpPath !== null && is_file($tmpPath)) {
            return $this->validateFileOnDisk($tmpPath, $ext);
        }

        return '';
    }

    /**
     * Validates an on-disk file via `finfo::file()` and an 8 KB magic-header probe without loading full file into RAM.
     */
    private function validateFileOnDisk(string $tmpPath, string $ext): string
    {
        $head = @file_get_contents($tmpPath, false, null, 0, 8192);
        if (!is_string($head) || $head === '') {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $rawMime = @$finfo->file($tmpPath);
        $detectedMime = is_string($rawMime) && $rawMime !== '' ? strtolower($rawMime) : self::MIME_OCTET_STREAM;
        if (
            in_array($detectedMime, self::FORBIDDEN_MIMES, true)
            || !in_array($detectedMime, self::EXTENSION_MIME_ALLOWLIST[$ext] ?? [], true)
        ) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }
        $this->assertMagicSignatureMatchesExtension($head, $ext);
        if (in_array($ext, ['txt', 'csv'], true) && $this->fileContainsNullByte($tmpPath)) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }

        return $detectedMime;
    }

    private function fileContainsNullByte(string $path): bool
    {
        $fh = @fopen($path, 'rb');
        if (!is_resource($fh)) {
            return true;
        }
        try {
            while (!feof($fh)) {
                $chunk = fread($fh, 65536);
                if (is_string($chunk) && str_contains($chunk, "\x00")) {
                    return true;
                }
            }
            return false;
        } finally {
            fclose($fh);
        }
    }

    /**
     * Validates raw file bytes against magic signatures, forbidden MIMEs, and extension-to-MIME allowlist.
     *
     * @throws CommentAttachmentException
     */
    public function validateBytesContent(string $bytes, string $ext): string
    {
        if ($bytes === '') {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }

        $detectedMime = $this->detectBufferMime($bytes);
        if (in_array($detectedMime, self::FORBIDDEN_MIMES, true)) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }

        $allowedMimes = self::EXTENSION_MIME_ALLOWLIST[$ext] ?? [];
        if (!in_array($detectedMime, $allowedMimes, true)) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }

        $this->assertMagicSignatureMatchesExtension($bytes, $ext);

        return $detectedMime;
    }

    private function detectBufferMime(string $bytes): string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->buffer($bytes);

        return is_string($detected) && $detected !== '' ? strtolower($detected) : 'application/octet-stream';
    }

    private function assertMagicSignatureMatchesExtension(string $bytes, string $ext): void
    {
        if ($ext === 'svg') {
            $this->assertSvgHeadSafe($bytes);
            return;
        }

        $head = strtolower(substr($bytes, 0, 4096));
        foreach (self::ACTIVE_MARKUP_MARKERS as $marker) {
            if (str_contains($head, $marker)) {
                throw CommentAttachmentException::forDisallowedExtension($ext);
            }
        }

        $matches = match ($ext) {
            'pdf' => str_starts_with($bytes, '%PDF-'),
            'png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'jpg', 'jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'gif' => str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'),
            'webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
            'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods' => str_starts_with($bytes, "PK\x03\x04")
                || str_starts_with($bytes, "PK\x05\x06"),
            'doc', 'xls', 'ppt' => str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            '7z' => str_starts_with($bytes, "7z\xBC\xAF\x27\x1C"),
            'txt', 'csv' => !str_contains($bytes, "\x00"),
            default => false,
        };

        if (!$matches) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }
    }

    private function assertSvgHeadSafe(string $bytes): void
    {
        $head = strtolower(substr($bytes, 0, 4096));
        if (
            !str_contains($head, '<svg')
            || str_contains($head, '<?php')
            || str_contains($head, '<?=')
            || str_contains($head, '<html')
            || str_contains($head, '<!doctype html')
        ) {
            throw CommentAttachmentException::forDisallowedExtension('svg');
        }
    }
}
