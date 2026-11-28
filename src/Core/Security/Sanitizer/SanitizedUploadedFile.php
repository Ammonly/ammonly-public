<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sanitizer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * PSR-7 UploadedFile decorator that exposes a sanitized client filename.
 *
 * @package App\Core\Security\Sanitizer
 */
final readonly class SanitizedUploadedFile implements UploadedFileInterface
{
    public function __construct(
        private UploadedFileInterface $inner,
        private string $sanitizedName
    ) {
    }

    public function getStream(): StreamInterface
    {
        return $this->inner->getStream();
    }

    public function moveTo(string $targetPath): void
    {
        $this->inner->moveTo($targetPath);
    }

    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    public function getError(): int
    {
        return $this->inner->getError();
    }

    public function getClientFilename(): string
    {
        return $this->sanitizedName;
    }

    public function getClientMediaType(): ?string
    {
        return $this->inner->getClientMediaType();
    }
}
