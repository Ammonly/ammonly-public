<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Presentation\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Application\Service\ExportStorageManager;
use App\Core\Http\Application\Service\FileDownloadService;
use Psr\Http\Message\ResponseInterface;

/**
 * Builds sandboxed streaming PSR-7 attachment responses for generated tabular exports
 * via centralized {@see FileDownloadService::sendTempFile()} (`ADR-0042`).
 *
 * @package App\Core\DataExchange\Presentation\Http
 */
final readonly class ExportDownloadResponseBuilder
{
    /**
     * @param array{file_path: string, file_name: string, mime_type: string, total_rows: int, size_bytes: int} $result
     */
    public static function build(array $result, ExportStorageManager $storageManager): ?ResponseInterface
    {
        $filePath = (string) $result['file_path'];

        return (new FileDownloadService())->sendTempFile(
            filePath: $filePath,
            attachmentName: (string) $result['file_name'],
            mimeType: (string) $result['mime_type'],
            cleanup: static function () use ($storageManager, $filePath): void {
                $storageManager->deleteExportFile($filePath);
            },
        );
    }
}
