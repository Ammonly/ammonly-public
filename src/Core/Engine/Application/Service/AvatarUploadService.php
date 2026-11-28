<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ImageUploadException;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Avatar Upload and Processing Service.
 *
 * Handles avatar validation, SafeStoragePathResolver storage containment, EXIF stripping,
 * square cropping, and strict encoder/extension parity without `@` error suppression.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class AvatarUploadService implements AvatarUploadServiceInterface
{
    public const int MAX_FILE_SIZE = 5242880; // 5 MB
    public const int TARGET_DIMENSION = 256;
    public const int MAX_IMAGE_DIMENSION = 8192;
    public const int MAX_IMAGE_PIXELS = 25000000;

    private const string MIME_JPEG = 'image/jpeg';
    private const string MIME_PNG = 'image/png';
    private const string MIME_WEBP = 'image/webp';
    private const string MIME_GIF = 'image/gif';

    private const array ALLOWED_MIME_TYPES = [
        self::MIME_JPEG => 'jpg',
        self::MIME_PNG  => 'png',
        self::MIME_WEBP => 'webp',
        self::MIME_GIF  => 'gif',
    ];

    /**
     * @param string      $publicPath    Root public filesystem directory.
     * @param string|null $tier          Optional explicit tier context.
     * @param bool|null   $webpSupported Optional WebP encoder override for deterministic testing.
     */
    public function __construct(
        private string $publicPath,
        private ?string $tier = null,
        private ?bool $webpSupported = null,
    ) {
    }

    /**
     * Processes an uploaded user avatar/photo, cropping to square and saving with encoder-aligned extension.
     *
     * @param UploadedFileInterface $file Uploaded PSR-7 file.
     * @return array{avatar_url: string, size: int, mime: string}
     */
    public function processUpload(UploadedFileInterface $file): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new ImageUploadException('Upload failed with error code: ' . $file->getError());
        }

        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::MAX_FILE_SIZE) {
            throw new InvalidArgumentException('File size exceeds maximum permitted avatar limit (5 MB).');
        }

        [$tempPath, $isScratchTemp] = $this->resolveTempPath($file);
        try {
            $mimeType = $this->detectMimeType($tempPath);
            if (!isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
                throw new InvalidArgumentException('Invalid image format. Allowed formats: JPEG, PNG, WebP, GIF.');
            }
            $this->assertBoundedImageDimensions($tempPath);

            $tierSlug = (new TierPrefixResolver())->resolveTier($this->tier)->value;
            $storageRelDir = 'uploads/avatars/' . $tierSlug;
            $this->ensureSafeTargetDirectory($storageRelDir);

            [$ext, $outputMime] = $this->resolveOutputFormat($mimeType);
            $destFileName = 'avatar_' . bin2hex(random_bytes(16)) . '.' . $ext;
            $destAbsPath = SafeStoragePathResolver::resolveWritable(
                $this->publicPath,
                $storageRelDir . '/' . $destFileName
            );
            if ($destAbsPath === null) {
                throw new ImageUploadException('Security path validation failure for avatar target.');
            }

            $this->processAndSaveSquareImage($tempPath, $destAbsPath, $mimeType);
            $fileSize = is_file($destAbsPath) ? filesize($destAbsPath) : false;

            return [
                'avatar_url' => '/' . $storageRelDir . '/' . $destFileName,
                'size'       => is_int($fileSize) ? $fileSize : 0,
                'mime'       => $outputMime,
            ];
        } finally {
            if ($isScratchTemp) {
                $this->deleteFileSafely($tempPath);
            }
        }
    }

    /**
     * Resolves output extension and MIME aligned strictly with the active GD encoder.
     *
     * @return array{0: string, 1: string} [extension, mimeType]
     */
    private function resolveOutputFormat(string $sourceMime): array
    {
        if ($this->isWebpEncodingEnabled()) {
            return ['webp', self::MIME_WEBP];
        }
        if ($sourceMime === self::MIME_PNG) {
            return ['png', self::MIME_PNG];
        }

        return ['jpg', self::MIME_JPEG];
    }

    private function isWebpEncodingEnabled(): bool
    {
        return $this->webpSupported ?? function_exists('imagewebp');
    }

    private function ensureSafeTargetDirectory(string $storageRelDir): void
    {
        $realPublic = realpath($this->publicPath);
        if ($realPublic === false || !is_dir($realPublic)) {
            throw new ImageUploadException('Failed to create storage directory for user avatars.');
        }

        $cursor = rtrim($realPublic, DIRECTORY_SEPARATOR);
        foreach (explode('/', $storageRelDir) as $segment) {
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor)) {
                throw new ImageUploadException('Security path validation failure for avatar target.');
            }
            if (!is_dir($cursor)) {
                $created = $this->invokeQuietly(static fn(): bool => mkdir($cursor, 0755, false));
                if (!$created && !is_dir($cursor)) {
                    throw new ImageUploadException('Failed to create storage directory for user avatars.');
                }
            }
        }
    }

    /** @return array{0: string, 1: bool} [path, isAllocatedScratchFile] */
    private function resolveTempPath(UploadedFileInterface $file): array
    {
        $uri = $file->getStream()->getMetadata('uri');
        if (is_string($uri) && file_exists($uri)) {
            return [$uri, false];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'avt_');
        if ($tmpFile === false) {
            throw new ImageUploadException('Failed to allocate temporary scratch file.');
        }

        $file->getStream()->rewind();
        $written = file_put_contents($tmpFile, $file->getStream()->getContents());
        $file->getStream()->rewind();
        if ($written === false) {
            $this->deleteFileSafely($tmpFile);
            throw new ImageUploadException('Failed to write temporary avatar scratch file.');
        }

        return [$tmpFile, true];
    }

    private function assertBoundedImageDimensions(string $path): void
    {
        $info = $this->invokeQuietly(static fn(): array|false => getimagesize($path));
        if (!is_array($info) || (int) $info[0] <= 0 || (int) $info[1] <= 0) {
            throw new InvalidArgumentException('Corrupted or unreadable image header.');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        if (
            $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || ($width * $height) > self::MAX_IMAGE_PIXELS
        ) {
            throw new InvalidArgumentException(
                'Image dimensions exceed maximum allowed bounds (8192x8192 / 25 MP).'
            );
        }
    }

    private function detectMimeType(string $path): string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo !== false ? finfo_file($finfo, $path) : false;
            if (is_string($mime) && $mime !== '') {
                return strtolower($mime);
            }
        }

        $info = $this->invokeQuietly(static fn(): array|false => getimagesize($path));

        return is_array($info) ? strtolower((string) $info['mime']) : 'application/octet-stream';
    }

    private function processAndSaveSquareImage(string $sourcePath, string $destPath, string $mimeType): void
    {
        if (!extension_loaded('gd')) {
            throw new ImageUploadException('GD extension is required for secure avatar image processing.');
        }

        $srcImage = $this->loadGdResource($sourcePath, $mimeType);
        if (!$srcImage instanceof \GdImage) {
            throw new InvalidArgumentException('Corrupted or polyglot image payload rejected during decode.');
        }

        $origWidth = imagesx($srcImage);
        $origHeight = imagesy($srcImage);
        if (
            $origWidth > self::MAX_IMAGE_DIMENSION
            || $origHeight > self::MAX_IMAGE_DIMENSION
            || ($origWidth * $origHeight) > self::MAX_IMAGE_PIXELS
        ) {
            throw new InvalidArgumentException('Decoded image dimensions exceed allowed safety limits.');
        }

        $cropSize = min($origWidth, $origHeight);
        $cropX = (int) max(0, ($origWidth - $cropSize) / 2);
        $cropY = (int) max(0, ($origHeight - $cropSize) / 2);

        $targetDim = self::TARGET_DIMENSION;
        $destImage = imagecreatetruecolor($targetDim, $targetDim);
        if ($destImage === false) {
            throw new ImageUploadException('Failed to allocate destination canvas for avatar.');
        }

        imagealphablending($destImage, false);
        imagesavealpha($destImage, true);
        imagecopyresampled(
            $destImage,
            $srcImage,
            0,
            0,
            $cropX,
            $cropY,
            $targetDim,
            $targetDim,
            $cropSize,
            $cropSize
        );

        $this->saveEncodedAvatar($destImage, $destPath, $mimeType);
    }

    private function loadGdResource(string $sourcePath, string $mimeType): ?\GdImage
    {
        $resource = $this->invokeQuietly(static fn(): \GdImage|false => match ($mimeType) {
            self::MIME_JPEG => imagecreatefromjpeg($sourcePath),
            self::MIME_PNG  => imagecreatefrompng($sourcePath),
            self::MIME_WEBP => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($sourcePath) : false,
            self::MIME_GIF  => imagecreatefromgif($sourcePath),
            default         => false,
        });

        return $resource instanceof \GdImage ? $resource : null;
    }

    private function saveEncodedAvatar(\GdImage $destImage, string $destPath, string $sourceMime): void
    {
        $useWebp = $this->isWebpEncodingEnabled();
        $saved = $this->invokeQuietly(static function () use ($useWebp, $sourceMime, $destImage, $destPath): bool {
            if ($useWebp) {
                return imagewebp($destImage, $destPath, 88);
            }

            return $sourceMime === self::MIME_PNG
                ? imagepng($destImage, $destPath, 6)
                : imagejpeg($destImage, $destPath, 88);
        });

        if (!$saved) {
            throw new ImageUploadException('Failed to encode and write processed avatar image.');
        }
    }

    private function deleteFileSafely(string $filePath): void
    {
        if (!is_file($filePath)) {
            return;
        }
        $removed = $this->invokeQuietly(static fn(): bool => unlink($filePath));
        if (!$removed) {
            error_log('[AvatarUploadService] Failed to delete temporary scratch file.');
        }
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function invokeQuietly(Closure $callback): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }
}
