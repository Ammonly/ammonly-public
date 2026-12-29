<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Validation\FileValidatorService;
use App\Modules\Workspace\Start\Comments\Domain\Exception\CommentAttachmentException;
use InvalidArgumentException;

/**
 * Strict magic-byte MIME-to-extension allowlist validator for comment file uploads.
 *
 * Delegates magic-byte, active-markup, PDF active-action, null-byte, and pixel-bomb
 * checks to centralized {@see FileValidatorService} (`ADR-0042`).
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
final readonly class CommentFileValidatorService
{
    private const array SUPPORTED_COMMENT_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'pdf',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods',
        'txt', 'csv', 'zip', '7z',
    ];

    public function __construct(
        private FileValidatorService $fileValidator = new FileValidatorService(),
    ) {
    }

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
        ?string $rawContent = null,
    ): string {
        $maxBytes = $maxFileSizeMb * 1048576;
        if ($fileSize > $maxBytes || $fileSize <= 0) {
            throw CommentAttachmentException::forExceededSize($fileSize, $maxFileSizeMb);
        }

        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (
            $this->fileValidator->isForbiddenExtension($ext)
            || !in_array($ext, $allowedExtensions, true)
            || !in_array($ext, self::SUPPORTED_COMMENT_EXTENSIONS, true)
        ) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }

        if ($rawContent !== null) {
            return $this->validateBytesContent($rawContent, $ext);
        }

        if ($tmpPath !== null && is_file($tmpPath)) {
            try {
                return $this->fileValidator->validateExtensionAndMagicFromFile($tmpPath, $ext);
            } catch (InvalidArgumentException) {
                throw CommentAttachmentException::forDisallowedExtension($ext);
            }
        }

        return '';
    }

    /**
     * Validates raw file bytes against magic signatures, forbidden MIMEs, and extension-to-MIME allowlist.
     *
     * @throws CommentAttachmentException
     */
    public function validateBytesContent(string $bytes, string $ext): string
    {
        try {
            return $this->fileValidator->validateExtensionAndMagicFromBuffer($bytes, $ext);
        } catch (InvalidArgumentException) {
            throw CommentAttachmentException::forDisallowedExtension($ext);
        }
    }
}
