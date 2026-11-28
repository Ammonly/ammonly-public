<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Documents\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\SvgXmlSanitizerService;
use App\Core\Security\Sanitizer\SvgXmlSanitizerServiceInterface;
use App\Modules\Documents\Domain\Exception\FileSizeExceededException;
use App\Modules\Documents\Domain\Exception\InvalidExtensionException;
use InvalidArgumentException;

/**
 * Validates document upload extensions, file size limits, magic bytes, and sanitizes SVG/XML payloads.
 *
 * @package App\Modules\Documents\Application\Service
 */
final readonly class DocumentFileValidator
{
    private const array FORBIDDEN_MIMES = [
        'application/x-dosexec',
        'application/x-executable',
        'application/x-sharedlib',
        'text/x-php',
        'application/x-httpd-php',
        'text/x-shellscript',
        'application/x-sh',
        'text/html',
        'application/xhtml+xml',
    ];
    private const array FORBIDDEN_EXTENSIONS = [
        'php', 'php8', 'phtml', 'pht', 'phtm', 'phar', 'sh', 'exe', 'dll',
        'html', 'htm', 'xhtml', 'svgz', 'js', 'mjs', 'bat', 'ps1', 'hta',
    ];

    private SvgXmlSanitizerServiceInterface $sanitizer;

    public function __construct(?SvgXmlSanitizerServiceInterface $sanitizer = null)
    {
        $this->sanitizer = $sanitizer ?? new SvgXmlSanitizerService();
    }

    /**
     * Validates file size and extension against system configuration parameters.
     *
     * @param array{allowed_extensions: array<string>, allow_other: bool, max_size_mb: int} $settings
     * @throws FileSizeExceededException If file size exceeds maximum permitted MB.
     * @throws InvalidExtensionException If file extension is not allowed.
     */
    public function validateFile(string $fileName, int $fileSize, array $settings): void
    {
        if ($fileSize <= 0) {
            throw new InvalidArgumentException('Uploaded file must not be empty.');
        }
        $maxBytes = $settings['max_size_mb'] * 1048576;
        if ($fileSize > $maxBytes) {
            throw FileSizeExceededException::forSize($fileSize, $settings['max_size_mb']);
        }

        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (
            $ext === ''
            || in_array($ext, self::FORBIDDEN_EXTENSIONS, true)
            || (!$settings['allow_other'] && !in_array($ext, $settings['allowed_extensions'], true))
        ) {
            throw InvalidExtensionException::forExtension($ext, $settings['allowed_extensions']);
        }
    }

    /**
     * Validates file magic bytes to block executable binaries and sanitizes SVG/XML content.
     */
    public function validateMagicBytesAndSanitize(string $tempPath, string $clientName): void
    {
        if (!is_file($tempPath)) {
            throw new InvalidArgumentException('Uploaded temporary file is missing or unreadable.');
        }

        $detectedMime = $this->detectMagicMime($tempPath);
        foreach (self::FORBIDDEN_MIMES as $badMime) {
            if (str_contains($detectedMime, $badMime)) {
                throw new InvalidArgumentException(
                    sprintf('Dangerous file payload rejected: detected MIME %s.', $detectedMime)
                );
            }
        }

        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        if ($ext === 'svg' || $ext === 'xml' || str_contains($detectedMime, 'xml')) {
            $this->sanitizer->sanitizeFile($tempPath);
        }
    }

    /**
     * Accurately probes magic bytes using PHP fileinfo.
     */
    public function detectMagicMime(string $path): string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mime = finfo_file($finfo, $path);
                if (is_string($mime) && $mime !== '') {
                    return strtolower($mime);
                }
            }
        }

        return 'application/octet-stream';
    }
}
