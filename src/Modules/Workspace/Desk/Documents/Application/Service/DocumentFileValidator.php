<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\SvgXmlSanitizerServiceInterface;
use App\Core\Security\Validation\FileValidatorService;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\FileSizeExceededException;
use App\Modules\Workspace\Desk\Documents\Domain\Exception\InvalidExtensionException;
use InvalidArgumentException;

/**
 * Validates document upload extensions, file size limits, magic bytes, and sanitizes SVG/XML payloads
 * by delegating low-level content verification to centralized {@see FileValidatorService} (`ADR-0042`).
 *
 * @package App\Modules\Workspace\Desk\Documents\Application\Service
 */
final readonly class DocumentFileValidator
{
    private FileValidatorService $fileValidator;

    public function __construct(
        ?SvgXmlSanitizerServiceInterface $sanitizer = null,
        ?FileValidatorService $fileValidator = null,
    ) {
        $this->fileValidator = $fileValidator ?? new FileValidatorService($sanitizer);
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
            $this->fileValidator->isForbiddenExtension($ext)
            || (!$settings['allow_other'] && !in_array($ext, $settings['allowed_extensions'], true))
        ) {
            throw InvalidExtensionException::forExtension($ext, $settings['allowed_extensions']);
        }
    }

    /**
     * Validates file magic bytes to block executable/active payloads and sanitizes SVG/XML content.
     */
    public function validateMagicBytesAndSanitize(string $tempPath, string $clientName): void
    {
        $this->fileValidator->validateMagicBytesAndSanitize($tempPath, $clientName);
    }

    /**
     * Accurately probes magic bytes using centralized FileValidatorService.
     */
    public function detectMagicMime(string $path): string
    {
        return $this->fileValidator->detectMimeFromFile($path);
    }
}
