<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentUploadService;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFile;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use UnexpectedValueException;

/**
 * Stages PSR-7 uploaded files into a tier-isolated sandbox directory and cleans up temp artifacts.
 */
final readonly class DocumentApiUploadStagingHelper
{
    private const string DEFAULT_MIME_TYPE = 'application/octet-stream';

    public function __construct(private DocumentUploadService $uploadService)
    {
    }

    /** @return array<array{tmp_name: string, name: string, size: int, type: string}> */
    public function extractUploadedFiles(ServerRequestInterface $request): array
    {
        $normalized = [];
        foreach ($request->getUploadedFiles() as $item) {
            $candidates = is_array($item) ? $item : [$item];
            foreach ($candidates as $sub) {
                if ($sub instanceof UploadedFileInterface && $sub->getError() === UPLOAD_ERR_OK) {
                    $normalized[] = $this->wrapPsr7File($sub);
                }
            }
        }

        return $normalized;
    }

    /** @return array{tmp_name: string, name: string, size: int, type: string} */
    private function wrapPsr7File(UploadedFileInterface $file): array
    {
        $stagingBase = $this->uploadService->resolveStorageBase() . DIRECTORY_SEPARATOR . '.staging';
        SafeDirectory::ensure($stagingBase, 0750);
        $stagingName = 'ammonly_doc_' . bin2hex(random_bytes(12)) . '.tmp';
        $tmpFile = SafeStoragePathResolver::resolveWritable($stagingBase, $stagingName);
        if ($tmpFile === null) {
            throw new UnexpectedValueException('Failed to resolve safe staging path for uploaded file.');
        }
        $file->moveTo($tmpFile);

        return [
            'tmp_name' => $tmpFile,
            'name'     => $file->getClientFilename() ?? 'file',
            'size'     => (int) ($file->getSize() ?? 0),
            'type'     => self::DEFAULT_MIME_TYPE,
        ];
    }

    /** @param array<int, array<string, mixed>> $files */
    public function cleanupStagedFiles(array $files): void
    {
        foreach ($files as $file) {
            $tmp = isset($file['tmp_name']) && is_string($file['tmp_name']) ? $file['tmp_name'] : '';
            if ($tmp !== '' && is_file($tmp)) {
                SafeFile::remove($tmp);
            }
        }
    }
}
