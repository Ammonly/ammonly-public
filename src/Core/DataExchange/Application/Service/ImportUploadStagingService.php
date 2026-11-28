<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Infrastructure\Reader\XmlPayloadSecurityGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Documents\Application\Service\DocumentFileValidator;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Validates and stages uploaded tabular import files into the actor's tier-isolated private directory.
 *
 * Enforces allowed extensions, XML upload byte caps, magic-byte validation, UTF-16/UTF-32 and
 * XMLReader XXE checks, and safe temp cleanup on rejection.
 *
 * @package App\Core\DataExchange\Application\Service
 */
final readonly class ImportUploadStagingService
{
    /** @var list<string> */
    private const array ALLOWED_EXTENSIONS = ['csv', 'xlsx', 'txt', 'json', 'xml'];

    public function __construct(
        private DocumentFileValidator $fileValidator,
        private ImportStagingPathResolver $stagingPathResolver,
        private XmlPayloadSecurityGuard $xmlSecurityGuard,
    ) {
    }

    /**
     * Validates and stages an uploaded import file, returning either the staged path or an HTTP error tuple.
     *
     * @param array<string, mixed> $files
     * @return array{ok: true, path: string}|array{ok: false, status: int, message: string}
     */
    public function stageUpload(array $files, string $moduleName, PermissionContext $ctx): array
    {
        $uploadedFile = $files['import_file'] ?? null;
        if (!$uploadedFile instanceof UploadedFileInterface || $uploadedFile->getError() !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'status' => 200, 'message' => 'No valid file uploaded.'];
        }

        $clientFilename = $uploadedFile->getClientFilename() ?? 'import.csv';
        $ext = strtolower(pathinfo($clientFilename, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            return ['ok' => false, 'status' => 400, 'message' => 'Invalid file type. Allowed: CSV, XLSX, JSON, XML.'];
        }

        return $this->moveAndValidate($uploadedFile, $clientFilename, $moduleName, $ext, $ctx);
    }

    /**
     * @return array{ok: true, path: string}|array{ok: false, status: int, message: string}
     */
    private function moveAndValidate(
        UploadedFileInterface $uploadedFile,
        string $clientFilename,
        string $moduleName,
        string $ext,
        PermissionContext $ctx
    ): array {
        $uploadSize = $uploadedFile->getSize();
        if ($ext === 'xml' && $uploadSize !== null && $uploadSize > XmlPayloadSecurityGuard::MAX_XML_BYTES) {
            return ['ok' => false, 'status' => 400, 'message' => 'Dangerous file payload rejected.'];
        }

        $cleanModule = preg_replace('/[^\w-]/', '', $moduleName) ?: 'module';
        $fileName = sprintf('import_%s_%s.%s', $cleanModule, bin2hex(random_bytes(6)), $ext);
        $tempPath = $this->stagingPathResolver->resolveWritableFilePath($ctx, $fileName);
        if ($tempPath === null) {
            return ['ok' => false, 'status' => 400, 'message' => 'Invalid or unauthorized import file reference.'];
        }

        $uploadedFile->moveTo($tempPath);

        return $this->validateStagedFile($tempPath, $clientFilename, $ext);
    }

    /** @var list<string> */
    private const array FORBIDDEN_XML_MIMES = [
        'application/x-dosexec',
        'application/x-executable',
        'application/x-sharedlib',
        'text/x-php',
        'application/x-httpd-php',
        'text/x-shellscript',
        'application/x-sh',
        'text/html',
        'application/xhtml+xml',
    ];

    /**
     * @return array{ok: true, path: string}|array{ok: false, status: int, message: string}
     */
    private function validateStagedFile(string $tempPath, string $clientFilename, string $ext): array
    {
        try {
            if ($ext === 'xml') {
                $this->assertSafeXmlMime($tempPath);
                $this->xmlSecurityGuard->assertSafeXmlFile($tempPath);
            } else {
                $this->fileValidator->validateMagicBytesAndSanitize($tempPath, $clientFilename);
            }

            return ['ok' => true, 'path' => $tempPath];
        } catch (InvalidArgumentException) {
            $this->safeUnlink($tempPath);

            return ['ok' => false, 'status' => 400, 'message' => 'Dangerous file payload rejected.'];
        }
    }

    private function assertSafeXmlMime(string $tempPath): void
    {
        $detectedMime = $this->fileValidator->detectMagicMime($tempPath);
        foreach (self::FORBIDDEN_XML_MIMES as $badMime) {
            if (str_contains($detectedMime, $badMime)) {
                throw new InvalidArgumentException(
                    sprintf('Dangerous file payload rejected: detected MIME %s.', $detectedMime)
                );
            }
        }
    }

    private function safeUnlink(string $path): void
    {
        if (is_file($path) && !is_link($path)) {
            set_error_handler(static fn(): bool => true);
            try {
                unlink($path);
            } finally {
                restore_error_handler();
            }
        }
    }
}
