<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Http\Stream;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\StreamInterface;

/**
 * PSR-7 stream decorator that closes the underlying file handle before invoking
 * a cleanup callback, ensuring safe post-download unlink on both Linux and Windows.
 *
 * @package App\Core\Http\Stream
 */
final class CleanupOnCloseStream implements StreamInterface
{
    private bool $cleanedUp = false;

    /** @param callable(): void $onClose */
    public function __construct(
        private readonly StreamInterface $inner,
        private readonly mixed $onClose,
    ) {
    }

    public function __destruct()
    {
        $this->close();
    }

    public function __toString(): string
    {
        return (string) $this->inner;
    }

    public function close(): void
    {
        $this->inner->close();
        if (!$this->cleanedUp) {
            $this->cleanedUp = true;
            ($this->onClose)();
        }
    }

    public function detach(): mixed
    {
        return $this->inner->detach();
    }

    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    public function tell(): int
    {
        return $this->inner->tell();
    }

    public function eof(): bool
    {
        return $this->inner->eof();
    }

    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->inner->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->inner->rewind();
    }

    public function isWritable(): bool
    {
        return $this->inner->isWritable();
    }

    public function write(string $string): int
    {
        return $this->inner->write($string);
    }

    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    public function read(int $length): string
    {
        return $this->inner->read($length);
    }

    public function getContents(): string
    {
        return $this->inner->getContents();
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $this->inner->getMetadata($key);
    }
}
