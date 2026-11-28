<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\UploadedFileInterface;

/**
 * Contract for Image Upload and Thumbnail Generation Service.
 *
 * @package App\Core\Engine\Application\Service
 */
interface ImageUploadServiceInterface
{
    /**
     * Processes and stores an uploaded image file, generating a thumbnail.
     *
     * @param UploadedFileInterface $file Uploaded PSR-7 file instance.
     * @param string $subfolder Optional relative subdirectory (default 'media').
     * @return array{
     *     name: string,
     *     path: string,
     *     thumb: string,
     *     size: int,
     *     mime: string,
     *     width: int,
     *     height: int
     * } Image metadata with public URLs.
     */
    public function uploadImage(UploadedFileInterface $file, string $subfolder = 'media'): array;
}
