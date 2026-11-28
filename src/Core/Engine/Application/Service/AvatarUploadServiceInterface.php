<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\UploadedFileInterface;

/**
 * Avatar Upload and Processing Service Contract.
 *
 * @package App\Core\Engine\Application\Service
 */
interface AvatarUploadServiceInterface
{
    /**
     * Processes an uploaded user avatar/photo, cropping to square and saving as WebP.
     *
     * @param UploadedFileInterface $file Uploaded PSR-7 file.
     * @return array{avatar_url: string, size: int, mime: string}
     */
    public function processUpload(UploadedFileInterface $file): array;
}
