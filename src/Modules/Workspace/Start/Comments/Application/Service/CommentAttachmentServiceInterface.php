<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Comments\Domain\Model\CommentAttachment;

/**
 * Interface for CommentAttachmentService.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
interface CommentAttachmentServiceInterface
{
    /**
     * Validates file size, extension and content MIME signature.
     */
    public function validateFile(string $fileName, int $fileSize, ?string $tmpPath = null): void;

    /**
     * Stores uploaded file outside document root and creates database attachment entity.
     */
    public function storeAttachment(
        string $tmpPath,
        string $clientName,
        int $fileSize,
        int $commentId,
        int $userId
    ): CommentAttachment;

    /**
     * Resolves absolute storage path from relative path.
     */
    public function resolveAbsolutePath(string $relativePath): ?string;

    /**
     * Resolves root storage base directory.
     */
    public function resolveStorageBase(): string;
}
