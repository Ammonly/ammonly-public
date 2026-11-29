<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Shared\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Storage\Application\Service\TierFileStorageService;
use App\Core\Tier\Domain\Model\AppTier;
use finfo;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Zero-Trust magic-byte file upload validator and isolated Tier 4 (`shop`) storage writer
 * for CPQ specification files (PDF, PNG, JPEG, WEBP, DXF) and RMA defect photo attachments.
 */
final readonly class ShopMagicByteUploadValidator
{
    private const int MAX_BYTES = 5_242_880; // 5 MiB

    public function __construct(
        private TierFileStorageService $storageService = new TierFileStorageService()
    ) {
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
        $size = strlen($bytes);
        if ($size < 8 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('File size must be between 8 bytes and 5 MB.');
        }
        $this->assertNoEmbeddedExecutablePayload($bytes);

        [$detectedProfile, $detectedMime, $safeExt] = $this->detectVerifiedMagicProfile(
            $bytes,
            (string) $file->getClientFilename()
        );
        if (!in_array($detectedProfile, $allowedProfiles, true)) {
            throw new InvalidArgumentException('File format is not allowed for this field.');
        }

        $rawBase = pathinfo((string) $file->getClientFilename(), PATHINFO_FILENAME);
        $baseName = preg_replace('/[^A-Za-z0-9_-]/', '_', $rawBase) ?? 'upload';
        $cleanName = substr(trim($baseName, '_') ?: 'upload', 0, 64) . '.' . $safeExt;
        $storageType = $detectedProfile === 'image' ? 'image' : 'pdf';
        $stored = $this->storageService->storeGeneratedFile(
            AppTier::from('shop'),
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

    private function assertNoEmbeddedExecutablePayload(string $bytes): void
    {
        $lower = strtolower($bytes);
        foreach (['<?php', '<?=', '<script', '<svg', '<!doctype html', '<html'] as $forbidden) {
            if (str_contains($lower, $forbidden)) {
                throw new InvalidArgumentException('Executable or active markup payloads are forbidden.');
            }
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function detectVerifiedMagicProfile(string $bytes, string $clientName): array
    {
        $finfoMime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        $binaryMatch = $this->matchBinarySignature($bytes, $finfoMime);
        if ($binaryMatch !== null) {
            return $binaryMatch;
        }

        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        $isDxf = $ext === 'dxf'
            && str_starts_with($finfoMime, 'text/')
            && preg_match('/^\s*0\r?\nSECTION\r?\n/s', $bytes) === 1;
        if ($isDxf) {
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
            if (preg_match('/^%PDF-\d\.\d/', $bytes) !== 1 || $finfoMime !== 'application/pdf') {
                throw new InvalidArgumentException('Invalid or malformed PDF document.');
            }
            if (preg_match('#/(JavaScript|JS|OpenAction|AA|Launch)\b#i', $bytes) === 1) {
                throw new InvalidArgumentException('PDF documents with active scripts or actions are forbidden.');
            }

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
            $imgInfo = @getimagesizefromstring($bytes);
            if (
                !is_array($imgInfo)
                || $imgInfo['mime'] !== $imageCandidate[1]
                || $finfoMime !== $imageCandidate[1]
            ) {
                throw new InvalidArgumentException('Image content does not match declared binary signature.');
            }

            return $imageCandidate;
        }

        return null;
    }
}
