<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Security\Validation\FileValidatorService;
use App\Core\Storage\Application\Service\TierFileStorageService;
use DomainException;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Zero-Trust magic-byte file upload validator and isolated Tier 4 (`shop`) storage writer
 * for CPQ specification files (PDF, PNG, JPEG, WEBP, DXF) and RMA defect photo attachments.
 */
final readonly class CmsMagicByteUploadValidator
{
    private const int MAX_BYTES = 5_242_880; // 5 MiB

    public function __construct(
        private TierFileStorageService $storageService = new TierFileStorageService(),
        private bool $requireDatabase = true,
        private FileValidatorService $fileValidator = new FileValidatorService(),
    ) {
    }

    /**
     * Validates raw file magic bytes and size bounds without persisting to disk.
     *
     * @param list<string> $allowedProfiles `'pdf'`, `'image'`, `'dxf'`
     * @return array{0: string, 1: string, 2: string, 3: string, 4: int}
     */
    public function validateOnly(
        UploadedFileInterface $file,
        array $allowedProfiles = ['pdf', 'image', 'dxf']
    ): array {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Uploaded file transfer failed.');
        }
        $reportedSize = $file->getSize();
        if ($reportedSize !== null && $reportedSize > self::MAX_BYTES) {
            throw new InvalidArgumentException('File size must be between 8 bytes and 5 MB.');
        }
        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $bytes = $stream->read(self::MAX_BYTES + 1);
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $size = strlen($bytes);
        if ($size < 8 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('File size must be between 8 bytes and 5 MB.');
        }
        $this->fileValidator->assertNoActiveMarkup($bytes);

        [$detectedProfile, $detectedMime, $safeExt] = $this->detectVerifiedMagicProfile(
            $bytes,
            (string) $file->getClientFilename()
        );
        if (!in_array($detectedProfile, $allowedProfiles, true)) {
            throw new InvalidArgumentException('File format is not allowed for this field.');
        }

        return [$bytes, $detectedProfile, $detectedMime, $safeExt, $size];
    }

    /**
     * Validates raw file magic bytes, rejects executable/script payloads, and stores in isolated Shop storage.
     *
     * @param list<string> $allowedProfiles `'pdf'`, `'image'`, `'dxf'`
     * @return array{download_hash: string, filename: string, mime: string, size: int}
     */
    public function validateAndStore(
        UploadedFileInterface $file,
        array $allowedProfiles = ['pdf', 'image', 'dxf'],
        string $moduleName = 'shop_cpq'
    ): array {
        [$bytes, $detectedProfile, $detectedMime, $safeExt, $size] = $this->validateOnly($file, $allowedProfiles);

        $rawBase = pathinfo((string) $file->getClientFilename(), PATHINFO_FILENAME);
        $baseName = preg_replace('/[^A-Za-z0-9_-]/', '_', $rawBase) ?? 'upload';
        $cleanName = substr(trim($baseName, '_') ?: 'upload', 0, 64) . '.' . $safeExt;
        if ($this->requireDatabase && !$this->storageService->hasDatabase()) {
            throw new DomainException('Shop upload storage requires an active database connection.');
        }
        $storageType = $detectedProfile === 'image' ? 'image' : 'pdf';
        $stored = $this->storageService->storeGeneratedFile(
            ActiveTierContext::tier(),
            $storageType,
            $cleanName,
            $bytes,
            $moduleName,
            'upload'
        );

        return [
            'download_hash' => $stored['download_hash'],
            'filename'      => $stored['filename'],
            'mime'          => $detectedMime,
            'size'          => $size,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function detectVerifiedMagicProfile(string $bytes, string $clientName): array
    {
        $finfoMime = $this->fileValidator->detectMimeFromBuffer($bytes);
        $this->fileValidator->assertSafeMime($finfoMime);
        $binaryMatch = $this->matchBinarySignature($bytes, $finfoMime);
        if ($binaryMatch !== null) {
            return $binaryMatch;
        }

        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        if ($ext === 'dxf') {
            $this->fileValidator->validateExtensionAndMagicFromBuffer($bytes, 'dxf');

            return ['dxf', 'application/dxf', 'dxf'];
        }

        throw new InvalidArgumentException('Unrecognized or invalid file magic bytes.');
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function matchBinarySignature(string $bytes, string $finfoMime): ?array
    {
        if (str_starts_with($bytes, '%PDF-')) {
            $this->fileValidator->assertSafePdfContent($bytes, $finfoMime);

            return ['pdf', 'application/pdf', 'pdf'];
        }

        $imageCandidate = null;
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            $imageCandidate = ['image', 'image/png', 'png'];
        } elseif (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            $imageCandidate = ['image', 'image/jpeg', 'jpg'];
        } elseif (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            $imageCandidate = ['image', 'image/webp', 'webp'];
        }

        if ($imageCandidate !== null) {
            [, , $imgMime] = $this->fileValidator->assertBoundedImageDimensionsFromBuffer($bytes);
            if ($imgMime !== $imageCandidate[1] || $finfoMime !== $imageCandidate[1]) {
                throw new InvalidArgumentException('Image content does not match declared binary signature.');
            }

            return $imageCandidate;
        }

        return null;
    }
}
