<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\{SvgXmlSanitizerService, SvgXmlSanitizerServiceInterface};
use finfo;
use InvalidArgumentException;

/**
 * Centralized Zero-Trust file upload validator (`ADR-0042`).
 */
final readonly class FileValidatorService
{
    public const int MAX_IMAGE_DIMENSION = 8192;
    public const int MAX_IMAGE_PIXELS = 25_000_000;

    private const string MIME_OCTET_STREAM = 'application/octet-stream';
    private const string MIME_TEXT_PLAIN = 'text/plain';
    private const string MIME_CDFV2 = 'application/cdfv2';
    private const string MIME_ZIP = 'application/zip';
    private const string MIME_PDF = 'application/pdf';
    private const string MIME_JPEG = 'image/jpeg';
    private const string MIME_PNG = 'image/png';
    private const string MIME_GIF = 'image/gif';
    private const string MIME_WEBP = 'image/webp';

    /** @var list<string> */
    public const array FORBIDDEN_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phtm', 'phar', 'inc',
        'htaccess', 'htpasswd', 'shtml', 'html', 'htm', 'xhtml', 'svgz', 'js', 'mjs', 'cjs',
        'exe', 'dll', 'so', 'sh', 'bash', 'bat', 'cmd', 'com', 'msi', 'ps1', 'hta',
        'jsp', 'jspx', 'asp', 'aspx', 'cgi', 'pl', 'py',
    ];

    /** @var list<string> */
    public const array FORBIDDEN_MIMES = [
        'text/html', 'application/xhtml+xml', 'text/x-php', 'application/x-httpd-php', 'application/x-php',
        'text/x-shellscript', 'application/x-sh', 'application/x-executable', 'application/x-dosexec',
        'application/x-sharedlib', 'application/javascript', 'text/javascript', 'application/x-javascript',
        'text/x-perl', 'text/x-python',
    ];

    /** @var list<string> */
    public const array ALLOWED_ZIP_MIMES = [self::MIME_ZIP, 'application/x-zip-compressed', self::MIME_OCTET_STREAM];

    /** @var list<string> */
    private const array RASTER_IMAGE_MIMES = [self::MIME_JPEG, self::MIME_PNG, self::MIME_WEBP, self::MIME_GIF];

    /** @var array<string, list<string>> */
    public const array EXTENSION_MIME_ALLOWLIST = [
        'jpg'  => [self::MIME_JPEG], 'jpeg' => [self::MIME_JPEG], 'png' => [self::MIME_PNG],
        'gif'  => [self::MIME_GIF], 'webp' => [self::MIME_WEBP], 'pdf' => [self::MIME_PDF],
        'svg'  => ['image/svg+xml', 'text/xml', 'application/xml', self::MIME_TEXT_PLAIN],
        'xml'  => ['text/xml', 'application/xml', self::MIME_TEXT_PLAIN],
        'json' => ['application/json', 'text/json', self::MIME_TEXT_PLAIN],
        'doc'  => ['application/msword', self::MIME_CDFV2, self::MIME_OCTET_STREAM],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', self::MIME_ZIP],
        'xls'  => ['application/vnd.ms-excel', self::MIME_CDFV2, self::MIME_OCTET_STREAM],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', self::MIME_ZIP],
        'ppt'  => ['application/vnd.ms-powerpoint', self::MIME_CDFV2, self::MIME_OCTET_STREAM],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', self::MIME_ZIP],
        'odt'  => ['application/vnd.oasis.opendocument.text', self::MIME_ZIP],
        'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', self::MIME_ZIP],
        'txt'  => [self::MIME_TEXT_PLAIN],
        'csv'  => [self::MIME_TEXT_PLAIN, 'text/csv', 'application/csv'],
        'dxf'  => [self::MIME_TEXT_PLAIN, 'application/dxf', 'image/vnd.dxf'],
        'zip'  => [self::MIME_ZIP, 'application/x-zip-compressed'],
        '7z'   => ['application/x-7z-compressed'],
    ];

    /** @var list<string> */
    private const array ACTIVE_MARKUP_MARKERS = ['<?php', '<?=', '<!doctype html', '<html', '<script', '<svg'];

    private SvgXmlSanitizerServiceInterface $svgSanitizer;

    public function __construct(?SvgXmlSanitizerServiceInterface $svgSanitizer = null)
    {
        $this->svgSanitizer = $svgSanitizer ?? new SvgXmlSanitizerService();
    }

    public function isForbiddenExtension(string $extension): bool
    {
        $clean = strtolower(trim($extension, ". \t\n\r\0\x0B"));
        return $clean === '' || in_array($clean, self::FORBIDDEN_EXTENSIONS, true);
    }

    public function isForbiddenMime(string $mimeType): bool
    {
        $lower = strtolower(trim($mimeType));
        return array_any(
            self::FORBIDDEN_MIMES,
            static fn(string $bad): bool => $lower === $bad || str_contains($lower, $bad)
        );
    }

    public function assertSafeMime(string $detectedMime): void
    {
        if ($this->isForbiddenMime($detectedMime)) {
            throw new InvalidArgumentException("Dangerous file payload rejected: detected MIME {$detectedMime}.");
        }
    }

    public function detectMimeFromFile(string $filePath): string
    {
        if (!is_file($filePath) || is_link($filePath)) {
            return self::MIME_OCTET_STREAM;
        }
        $rawMime = $this->invokeQuietly(static fn(): string|false => (new finfo(FILEINFO_MIME_TYPE))->file($filePath));
        if (is_string($rawMime) && $rawMime !== '') {
            return strtolower($rawMime);
        }
        $imageInfo = $this->invokeQuietly(static fn(): array|false => getimagesize($filePath));

        return is_array($imageInfo) ? strtolower((string) $imageInfo['mime']) : self::MIME_OCTET_STREAM;
    }

    public function detectMimeFromBuffer(string $bytes): string
    {
        if ($bytes === '') {
            return self::MIME_OCTET_STREAM;
        }
        $detected = $this->invokeQuietly(static fn(): string|false => (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes));

        return is_string($detected) && $detected !== '' ? strtolower($detected) : self::MIME_OCTET_STREAM;
    }

    public function assertNoActiveMarkup(string $bytes, bool $allowSvgTag = false): void
    {
        $lower = strtolower($bytes);
        foreach (self::ACTIVE_MARKUP_MARKERS as $marker) {
            if ($allowSvgTag && $marker === '<svg') {
                continue;
            }
            if (str_contains($lower, $marker)) {
                throw new InvalidArgumentException('Executable or active markup payloads are forbidden.');
            }
        }
    }

    public function assertSafePdfContent(string $bytes, ?string $detectedMime = null): void
    {
        $mime = $detectedMime ?? $this->detectMimeFromBuffer($bytes);
        if (preg_match('/^%PDF-\d\.\d/', $bytes) !== 1 || $mime !== self::MIME_PDF) {
            throw new InvalidArgumentException('Invalid or malformed PDF document.');
        }
        if (preg_match('#/(JavaScript|JS|OpenAction|AA|Launch)\b#i', $bytes) === 1) {
            throw new InvalidArgumentException('PDF documents with active scripts or actions are forbidden.');
        }
        $this->assertNoActiveMarkup($bytes);
    }

    /** @return array{0: int, 1: int, 2: string} [width, height, mime] */
    public function assertBoundedImageDimensions(
        string $filePath, int $maxDimension = self::MAX_IMAGE_DIMENSION, int $maxPixels = self::MAX_IMAGE_PIXELS,
    ): array {
        $info = $this->invokeQuietly(static fn(): array|false => getimagesize($filePath));

        return $this->validateImageSizeTuple($info, $maxDimension, $maxPixels);
    }

    /** @return array{0: int, 1: int, 2: string} [width, height, mime] */
    public function assertBoundedImageDimensionsFromBuffer(
        string $bytes, int $maxDimension = self::MAX_IMAGE_DIMENSION, int $maxPixels = self::MAX_IMAGE_PIXELS,
    ): array {
        $info = $this->invokeQuietly(static fn(): array|false => getimagesizefromstring($bytes));

        return $this->validateImageSizeTuple($info, $maxDimension, $maxPixels);
    }

    public function hasZipMagicBytes(string $bytes): bool
    {
        return str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "PK\x05\x06");
    }

    public function assertValidZipFile(string $zipPath): string
    {
        if (!is_file($zipPath) || is_link($zipPath) || !is_readable($zipPath)) {
            throw new InvalidArgumentException('ZIP archive file is missing or unreadable.');
        }
        $head = $this->invokeQuietly(static fn(): string|false => file_get_contents($zipPath, false, null, 0, 4));
        if (!is_string($head) || !$this->hasZipMagicBytes($head)) {
            throw new InvalidArgumentException('Invalid ZIP magic bytes rejected.');
        }
        $mime = $this->detectMimeFromFile($zipPath);
        if (!in_array($mime, self::ALLOWED_ZIP_MIMES, true)) {
            throw new InvalidArgumentException(sprintf('Disallowed archive MIME type "%s" rejected.', $mime));
        }

        return $mime;
    }

    public function fileContainsNullByte(string $filePath): bool
    {
        $fh = $this->invokeQuietly(static fn(): mixed => fopen($filePath, 'rb'));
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

    public function sanitizeSvgFile(string $filePath, ?string $allowedBaseDir = null): void
    {
        if ($allowedBaseDir !== null && $this->svgSanitizer instanceof SvgXmlSanitizerService) {
            $this->svgSanitizer->sanitizeFile($filePath, $allowedBaseDir);

            return;
        }
        $this->svgSanitizer->sanitizeFile($filePath);
    }

    /** Validates on-disk file magic bytes, PDF active actions, image pixel bounds, and sanitizes SVG/XML in place. */
    public function validateMagicBytesAndSanitize(
        string $tempPath, string $clientName, bool $sanitizeXml = true,
    ): string {
        if (!is_file($tempPath) || is_link($tempPath)) {
            throw new InvalidArgumentException('Uploaded temporary file is missing or unreadable.');
        }
        $detectedMime = $this->detectMimeFromFile($tempPath);
        $this->assertSafeMime($detectedMime);
        if ($detectedMime === self::MIME_PDF) {
            $raw = $this->invokeQuietly(static fn(): string|false => file_get_contents($tempPath));
            if (!is_string($raw)) {
                throw new InvalidArgumentException('Invalid or malformed PDF document.');
            }
            $this->assertSafePdfContent($raw, $detectedMime);
        } elseif (in_array($detectedMime, self::RASTER_IMAGE_MIMES, true)) {
            $this->assertBoundedImageDimensions($tempPath);
        }
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        if ($sanitizeXml && ($ext === 'svg' || $ext === 'xml' || str_contains($detectedMime, 'xml'))) {
            $this->svgSanitizer->sanitizeFile($tempPath);
        }
        return $detectedMime;
    }

    /** Validates extension-to-MIME allowlist parity and binary magic signature for raw file bytes. */
    public function validateExtensionAndMagicFromBuffer(string $bytes, string $extension): string
    {
        $ext = strtolower(trim($extension));
        if ($bytes === '' || $this->isForbiddenExtension($ext) || !isset(self::EXTENSION_MIME_ALLOWLIST[$ext])) {
            throw new InvalidArgumentException(sprintf('Disallowed or empty file payload for ".%s".', $ext));
        }
        $detectedMime = $this->detectMimeFromBuffer($bytes);
        $this->assertSafeMime($detectedMime);
        if (!in_array($detectedMime, self::EXTENSION_MIME_ALLOWLIST[$ext], true)) {
            throw new InvalidArgumentException(sprintf('MIME "%s" does not match ".%s".', $detectedMime, $ext));
        }
        $this->assertMagicSignatureMatchesExtension($bytes, $ext, $detectedMime, true);
        return $detectedMime;
    }

    /** Validates extension-to-MIME allowlist parity and binary magic signature for an on-disk file. */
    public function validateExtensionAndMagicFromFile(string $filePath, string $extension): string
    {
        $ext = strtolower(trim($extension));
        if ($this->isForbiddenExtension($ext) || !isset(self::EXTENSION_MIME_ALLOWLIST[$ext])) {
            throw new InvalidArgumentException(sprintf('Disallowed extension ".%s".', $ext));
        }
        $head = $this->invokeQuietly(static fn(): string|false => file_get_contents($filePath, false, null, 0, 8192));
        if (!is_string($head) || $head === '') {
            throw new InvalidArgumentException('Uploaded file is empty or unreadable.');
        }
        $detectedMime = $this->detectMimeFromFile($filePath);
        $this->assertSafeMime($detectedMime);
        if (!in_array($detectedMime, self::EXTENSION_MIME_ALLOWLIST[$ext], true)) {
            throw new InvalidArgumentException(sprintf('MIME "%s" does not match ".%s".', $detectedMime, $ext));
        }
        $this->assertMagicSignatureMatchesExtension($head, $ext, $detectedMime, false);
        if ($detectedMime === self::MIME_PDF) {
            $fullPdf = $this->invokeQuietly(static fn(): string|false => file_get_contents($filePath));
            if (is_string($fullPdf)) {
                $this->assertSafePdfContent($fullPdf, $detectedMime);
            }
        } elseif (in_array($detectedMime, self::RASTER_IMAGE_MIMES, true)) {
            $this->assertBoundedImageDimensions($filePath);
        } elseif (in_array($ext, ['txt', 'csv', 'json', 'xml', 'svg', 'dxf'], true)) {
            if (in_array($ext, ['txt', 'csv'], true) && $this->fileContainsNullByte($filePath)) {
                throw new InvalidArgumentException('Text payload contains forbidden null byte.');
            }
            $this->assertFileStreamNoActiveMarkup($filePath, $ext === 'svg');
        }
        return $detectedMime;
    }

    private function assertFileStreamNoActiveMarkup(string $filePath, bool $allowSvgTag): void
    {
        $fh = $this->invokeQuietly(static fn(): mixed => fopen($filePath, 'rb'));
        if (!is_resource($fh)) {
            throw new InvalidArgumentException('Uploaded file is empty or unreadable.');
        }
        $tail = '';
        try {
            while (!feof($fh)) {
                $chunk = fread($fh, 65536);
                if (is_string($chunk) && $chunk !== '') {
                    $window = $tail . $chunk;
                    $this->assertNoActiveMarkup($window, $allowSvgTag);
                    $tail = substr($window, -32);
                }
            }
        } finally {
            fclose($fh);
        }
    }

    private function assertMagicSignatureMatchesExtension(
        string $bytes, string $ext, string $detectedMime, bool $isFullBuffer,
    ): void {
        if ($ext === 'svg') {
            $head = strtolower(substr($bytes, 0, 4096));
            if (!str_contains($head, '<svg')) {
                throw new InvalidArgumentException('SVG payload is missing <svg> root marker.');
            }
            $this->assertNoActiveMarkup(substr($bytes, 0, 4096), true);
            return;
        }
        $this->assertNoActiveMarkup($isFullBuffer ? $bytes : substr($bytes, 0, 4096));
        if ($ext === 'pdf' && $isFullBuffer) {
            $this->assertSafePdfContent($bytes, $detectedMime);
            return;
        }
        if ($isFullBuffer && in_array($detectedMime, self::RASTER_IMAGE_MIMES, true)) {
            [, , $imgMime] = $this->assertBoundedImageDimensionsFromBuffer($bytes);
            if ($imgMime !== $detectedMime) {
                throw new InvalidArgumentException('Image content does not match declared binary signature.');
            }
        }
        if (!$this->matchesBinaryExtensionHeader($bytes, $ext)) {
            throw new InvalidArgumentException(sprintf('Binary header signature mismatch for ".%s".', $ext));
        }
    }

    private function matchesBinaryExtensionHeader(string $bytes, string $ext): bool
    {
        return match ($ext) {
            'pdf' => str_starts_with($bytes, '%PDF-'),
            'png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'jpg', 'jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'gif' => str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'),
            'webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
            'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods' => $this->hasZipMagicBytes($bytes),
            'doc', 'xls', 'ppt' => str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            '7z' => str_starts_with($bytes, "7z\xBC\xAF\x27\x1C"),
            'dxf' => preg_match('/^\s*0\r?\nSECTION\r?\n/s', $bytes) === 1 && !str_contains($bytes, "\x00"),
            'txt', 'csv', 'json', 'xml' => !str_contains($bytes, "\x00"),
            default => false,
        };
    }

    /** @param array<int|string, mixed>|false $info @return array{0: int, 1: int, 2: string} */
    private function validateImageSizeTuple(array|false $info, int $maxDimension, int $maxPixels): array
    {
        if (!is_array($info) || (int) ($info[0] ?? 0) <= 0 || (int) ($info[1] ?? 0) <= 0) {
            throw new InvalidArgumentException('Corrupted or unreadable image dimensions.');
        }
        [$width, $height] = [(int) $info[0], (int) $info[1]];
        if ($width > $maxDimension || $height > $maxDimension || ($width * $height) > $maxPixels) {
            throw new InvalidArgumentException('Image dimensions exceed maximum allowed bounds (8192x8192 / 25 MP).');
        }
        return [$width, $height, strtolower((string) ($info['mime'] ?? self::MIME_OCTET_STREAM))];
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function invokeQuietly(callable $callback): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }
}
