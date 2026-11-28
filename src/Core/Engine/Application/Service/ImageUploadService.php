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
 * Image Upload and Thumbnail Generation Service.
 *
 * Enforces strict subfolder allowlisting, SafeStoragePathResolver containment, private scratch
 * GD re-encoding before atomic placement into public uploads, and thumbnail generation.
 *
 * @package App\Core\Engine\Application\Service
 */
final class ImageUploadService implements ImageUploadServiceInterface
{
    public const string MIME_JPEG = 'image/jpeg';
    public const string MIME_PNG = 'image/png';
    public const string MIME_WEBP = 'image/webp';
    public const string MIME_GIF = 'image/gif';

    public const int MAX_IMAGE_DIMENSION = 8192;
    public const int MAX_IMAGE_PIXELS = 25000000;

    private const int MAX_FILE_SIZE = 10485760; // 10 MB
    private const int THUMB_MAX_WIDTH = 320;
    private const int THUMB_MAX_HEIGHT = 320;
    private const string SUBFOLDER_PATTERN = '/^[a-z0-9_-]+(?:\/[a-z0-9_-]+)*$/D';
    private const string ERR_CREATE_DIR = 'Failed to create upload target directory.';

    private const array ALLOWED_MIME_TYPES = [
        self::MIME_JPEG => 'jpg', self::MIME_PNG => 'png', self::MIME_WEBP => 'webp', self::MIME_GIF => 'gif',
    ];

    public function __construct(private readonly string $publicPath, private readonly ?bool $webpSupported = null)
    {
    }

    /**
     * Processes and stores an uploaded image file, generating a thumbnail.
     *
     * @return array{name: string, path: string, thumb: string, size: int, mime: string, width: int, height: int}
     */
    public function uploadImage(UploadedFileInterface $file, string $subfolder = 'media'): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new ImageUploadException(
                sprintf('Failed to upload file due to an error (code %d).', $file->getError())
            );
        }
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > self::MAX_FILE_SIZE) {
            throw new InvalidArgumentException('File size exceeds the maximum allowed limit of 10 MB.');
        }

        $validatedSubfolder = $this->assertValidSubfolder($subfolder);
        [$tempPath, $isScratchTemp] = $this->resolveTempPath($file);

        try {
            $mimeType = $this->detectMimeType($tempPath);
            if (!isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
                throw new InvalidArgumentException(
                    "Unsupported image format: {$mimeType}. Allowed formats: JPEG, PNG, WebP, GIF."
                );
            }
            $dimensions = $this->assertBoundedDimensions($tempPath);
            $target = $this->prepareTargetDescriptor($validatedSubfolder, self::ALLOWED_MIME_TYPES[$mimeType]);
            $this->reencodeAndPublishImage($tempPath, $target, $mimeType, $dimensions);

            return $this->buildUploadMetadata($file, $target, $size, $mimeType, $dimensions);
        } finally {
            if ($isScratchTemp) {
                $this->deleteFileSafely($tempPath);
            }
        }
    }

    private function assertValidSubfolder(string $subfolder): string
    {
        if (preg_match(self::SUBFOLDER_PATTERN, $subfolder) !== 1 || str_contains($subfolder, '..')) {
            throw new InvalidArgumentException('Invalid upload subfolder path.');
        }

        return $subfolder;
    }

    /**
     * @return array{
     *     uploadsRoot: string, subRel: string, mainName: string, thumbName: string,
     *     mainRel: string, thumbRel: string, mainAbs: string, thumbAbs: string
     * }
     */
    private function prepareTargetDescriptor(string $validatedSubfolder, string $extension): array
    {
        [$uploadsRoot, $subRel] = $this->ensureUploadTargetDirectory($validatedSubfolder);
        $baseName = 'img_' . bin2hex(random_bytes(8));
        $mainName = "{$baseName}.{$extension}";
        $thumbName = "thumb_{$baseName}.{$extension}";
        $mainRel = "{$subRel}/{$mainName}";
        $thumbRel = "{$subRel}/{$thumbName}";

        return [
            'uploadsRoot' => $uploadsRoot, 'subRel' => $subRel, 'mainName' => $mainName, 'thumbName' => $thumbName,
            'mainRel' => $mainRel, 'thumbRel' => $thumbRel,
            'mainAbs' => $this->resolveSafeDestination($uploadsRoot, $mainRel),
            'thumbAbs' => $this->resolveSafeDestination($uploadsRoot, $thumbRel),
        ];
    }

    /**
     * @param array{subRel: string, mainName: string, thumbName: string, mainAbs: string} $target
     * @param array{0: int, 1: int}                                                       $dimensions
     * @return array{name: string, path: string, thumb: string, size: int, mime: string, width: int, height: int}
     */
    private function buildUploadMetadata(
        UploadedFileInterface $file, array $target, int $fallbackSize, string $mimeType, array $dimensions,
    ): array {
        $safeClientName = (string) preg_replace('/[^\w\s.\-()]/u', '_', (string) $file->getClientFilename());
        $diskSize = is_file($target['mainAbs']) ? filesize($target['mainAbs']) : false;
        $relativeDir = 'uploads/' . $target['subRel'];

        return [
            'name' => $safeClientName !== '' ? $safeClientName : $target['mainName'],
            'path' => '/' . $relativeDir . '/' . $target['mainName'],
            'thumb' => '/' . $relativeDir . '/' . $target['thumbName'],
            'size' => is_int($diskSize) && $diskSize > 0 ? $diskSize : $fallbackSize,
            'mime' => $mimeType, 'width' => $dimensions[0], 'height' => $dimensions[1],
        ];
    }

    /** @return array{0: string, 1: bool} */
    private function resolveTempPath(UploadedFileInterface $file): array
    {
        $uri = $file->getStream()->getMetadata('uri');
        if (is_string($uri) && file_exists($uri)) {
            return [$uri, false];
        }
        $tmpFile = $this->allocateScratchFile('upl_');
        $file->getStream()->rewind();
        $written = file_put_contents($tmpFile, $file->getStream()->getContents());
        $file->getStream()->rewind();
        if ($written === false) {
            $this->deleteFileSafely($tmpFile);
            throw new ImageUploadException('Failed to write temporary scratch file for image validation.');
        }

        return [$tmpFile, true];
    }

    private function allocateScratchFile(string $prefix): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), $prefix);
        if ($tmpFile === false) {
            throw new ImageUploadException('Failed to allocate temporary scratch file for image processing.');
        }

        return $tmpFile;
    }

    /** @return array{0: int, 1: int} */
    private function assertBoundedDimensions(string $path): array
    {
        [$width, $height] = $this->resolveDimensions($path);
        if ($width <= 0 || $height <= 0) {
            throw new InvalidArgumentException('Corrupted or unreadable image dimensions.');
        }
        $exceedsMax = $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || ($width * $height) > self::MAX_IMAGE_PIXELS;
        if ($exceedsMax) {
            throw new InvalidArgumentException('Image dimensions exceed maximum allowed bounds (8192x8192 / 25 MP).');
        }

        return [$width, $height];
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
        $imageInfo = $this->invokeQuietly(static fn(): array|false => getimagesize($path));

        return is_array($imageInfo) ? strtolower((string) $imageInfo['mime']) : 'application/octet-stream';
    }

    /** @return array{0: int, 1: int} */
    private function resolveDimensions(string $path): array
    {
        $info = $this->invokeQuietly(static fn(): array|false => getimagesize($path));

        return is_array($info) ? [(int) $info[0], (int) $info[1]] : [0, 0];
    }

    private function reencodeMainImage(
        string $sourcePath, string $destPath, string $mimeType, int $width, int $height,
    ): void {
        [$srcImage, $cleanImage] = $this->prepareGdSourceAndCanvas(
            $sourcePath, $mimeType, $width, $height, $width, $height
        );
        imagecopy($cleanImage, $srcImage, 0, 0, 0, 0, $width, $height);
        $this->saveGdResource($cleanImage, $destPath, $mimeType, 90);
    }

    /** @return array{0: \GdImage, 1: \GdImage} */
    private function prepareGdSourceAndCanvas(
        string $sourcePath, string $mimeType, int $origWidth, int $origHeight, int $dstWidth, int $dstHeight,
    ): array {
        if ($origWidth <= 0 || $origHeight <= 0 || !extension_loaded('gd')) {
            throw new ImageUploadException('GD extension is required for secure image re-encoding.');
        }
        $srcImage = $this->loadGdResource($sourcePath, $mimeType);
        if ($srcImage === null) {
            throw new InvalidArgumentException('Corrupted or polyglot image payload rejected during decode.');
        }
        $canvas = imagecreatetruecolor($dstWidth, $dstHeight);
        if ($canvas === false) {
            throw new ImageUploadException('Failed to allocate destination canvas for image re-encoding.');
        }
        $this->configureAlphaChannel($canvas, $mimeType);

        return [$srcImage, $canvas];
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

    private function configureAlphaChannel(\GdImage $canvas, string $mimeType): void
    {
        if ($mimeType === self::MIME_PNG || $mimeType === self::MIME_WEBP || $mimeType === self::MIME_GIF) {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
        }
    }

    private function saveGdResource(\GdImage $canvas, string $destPath, string $mimeType, int $quality = 85): void
    {
        if ($mimeType === self::MIME_WEBP && !($this->webpSupported ?? function_exists('imagewebp'))) {
            throw new ImageUploadException('WebP image encoding is not supported by the server GD extension.');
        }
        $saved = $this->invokeQuietly(static fn(): bool => match ($mimeType) {
            self::MIME_JPEG => imagejpeg($canvas, $destPath, $quality),
            self::MIME_PNG  => imagepng($canvas, $destPath, 6),
            self::MIME_WEBP => imagewebp($canvas, $destPath, $quality),
            self::MIME_GIF  => imagegif($canvas, $destPath),
            default         => false,
        });
        if (!$saved) {
            throw new ImageUploadException('Failed to save encoded image payload.');
        }
    }

    private function generateThumbnail(
        string $sourcePath, string $destPath, string $mimeType, int $origWidth, int $origHeight,
    ): void {
        $ratio = min(self::THUMB_MAX_WIDTH / max(1, $origWidth), self::THUMB_MAX_HEIGHT / max(1, $origHeight));
        $newWidth = (int) max(1, round($origWidth * min(1.0, $ratio)));
        $newHeight = (int) max(1, round($origHeight * min(1.0, $ratio)));
        [$srcImage, $thumbImage] = $this->prepareGdSourceAndCanvas(
            $sourcePath, $mimeType, $origWidth, $origHeight, $newWidth, $newHeight
        );
        imagecopyresampled($thumbImage, $srcImage, 0, 0, 0, 0, $newWidth, $newHeight, $origWidth, $origHeight);
        $this->saveGdResource($thumbImage, $destPath, $mimeType, 85);
    }

    /** @return array{0: string, 1: string} */
    private function ensureUploadTargetDirectory(string $validatedSubfolder): array
    {
        $realPublic = realpath($this->publicPath);
        if ($realPublic === false || !is_dir($realPublic)) {
            throw new ImageUploadException(self::ERR_CREATE_DIR);
        }
        $uploadsRoot = rtrim($realPublic, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'uploads';
        $this->ensureSafeDirectoryNode($uploadsRoot);
        $tierSlug = (new TierPrefixResolver())->resolveTier()->value;
        $tierSegment = str_ends_with($validatedSubfolder, '/' . $tierSlug) || $validatedSubfolder === $tierSlug
            ? $validatedSubfolder
            : $validatedSubfolder . '/' . $tierSlug;
        $subRelativeDir = $tierSegment . '/' . date('Y/m');
        $cursor = $uploadsRoot;
        foreach (explode('/', $subRelativeDir) as $segment) {
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            $this->ensureSafeDirectoryNode($cursor);
        }

        return [$uploadsRoot, $subRelativeDir];
    }

    private function ensureSafeDirectoryNode(string $directoryPath): void
    {
        if (is_link($directoryPath)) {
            throw new InvalidArgumentException('Upload destination cannot traverse a symbolic link.');
        }
        if (is_dir($directoryPath)) {
            return;
        }
        if (!$this->invokeQuietly(static fn(): bool => mkdir($directoryPath, 0755, false)) && !is_dir($directoryPath)) {
            throw new ImageUploadException(self::ERR_CREATE_DIR);
        }
    }

    private function resolveSafeDestination(string $uploadsRoot, string $relativePath): string
    {
        $resolved = SafeStoragePathResolver::resolveWritable($uploadsRoot, $relativePath);
        if ($resolved === null) {
            throw new InvalidArgumentException('Unsafe upload destination path rejected.');
        }

        return $resolved;
    }

    /**
     * @param array{uploadsRoot: string, mainRel: string, thumbRel: string, mainAbs: string, thumbAbs: string} $target
     * @param array{0: int, 1: int}                                                                            $dims
     */
    private function reencodeAndPublishImage(string $sourcePath, array $target, string $mimeType, array $dims): void
    {
        $cleanMainTmp = $this->allocateScratchFile('imgm_');
        $cleanThumbTmp = $this->allocateScratchFile('imgt_');
        try {
            $this->reencodeMainImage($sourcePath, $cleanMainTmp, $mimeType, $dims[0], $dims[1]);
            $this->generateThumbnail($cleanMainTmp, $cleanThumbTmp, $mimeType, $dims[0], $dims[1]);
            $this->publishCleanFile($cleanMainTmp, $target['mainAbs']);
            $this->publishCleanFile($cleanThumbTmp, $target['thumbAbs']);
        } catch (\Exception $publishError) {
            $this->cleanupPublishedFile($target['uploadsRoot'], $target['mainRel']);
            $this->cleanupPublishedFile($target['uploadsRoot'], $target['thumbRel']);
            throw $publishError;
        } finally {
            $this->deleteFileSafely($cleanMainTmp);
            $this->deleteFileSafely($cleanThumbTmp);
        }
    }

    private function publishCleanFile(string $cleanSource, string $safeDestination): void
    {
        if ($this->invokeQuietly(static fn(): bool => rename($cleanSource, $safeDestination))) {
            return;
        }
        if (!$this->invokeQuietly(static fn(): bool => copy($cleanSource, $safeDestination))) {
            throw new ImageUploadException('Failed to store processed image file.');
        }
        $this->deleteFileSafely($cleanSource);
    }

    private function cleanupPublishedFile(string $uploadsRoot, string $relativePath): void {
        $safeTarget = SafeStoragePathResolver::resolveWritable($uploadsRoot, $relativePath);
        if ($safeTarget !== null) { $this->deleteFileSafely($safeTarget); }
    }
    private function deleteFileSafely(string $filePath): void {
        if (is_file($filePath) && !$this->invokeQuietly(static fn(): bool => unlink($filePath))) {
            error_log('[ImageUploadService] Failed to clean up temporary or published image file.');
        }
    }
    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    private function invokeQuietly(Closure $callback): mixed {
        set_error_handler(static fn(): bool => true);
        try { return $callback(); } finally { restore_error_handler(); }
    }
}
