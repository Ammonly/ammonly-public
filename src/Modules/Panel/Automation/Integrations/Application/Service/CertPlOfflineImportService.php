<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Provider\CertPlWarningListProvider;
use InvalidArgumentException;
use PDO;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Application service for air-gapped / offline import of CERT Polska Warning List v2
 * (`.txt` or `.json`) into `p_security_threat_feed_domains`.
 */
final readonly class CertPlOfflineImportService
{
    private const int MAX_FEED_BYTES = 10485760;

    public function __construct(
        private ?CertPlWarningListProvider $provider = null,
        private ?PDO $pdo = null,
    ) {
    }

    /**
     * @param array<string, mixed> $uploadedFiles
     * @return array{imported: int, removed: int, batchId: string}
     */
    public function importFeed(string $inlinePayload, array $uploadedFiles = []): array
    {
        $rawContent = $this->extractRawContent($inlinePayload, $uploadedFiles);
        if ($rawContent === '') {
            throw new InvalidArgumentException('Feed payload or uploaded .txt/.json file is required.');
        }
        if (strlen($rawContent) > self::MAX_FEED_BYTES) {
            throw new InvalidArgumentException('Feed payload exceeds maximum 10 MiB limit.');
        }
        if (str_contains($rawContent, "\0") || !mb_check_encoding($rawContent, 'UTF-8')) {
            throw new InvalidArgumentException('Feed payload must be valid UTF-8 text or JSON without NUL bytes.');
        }

        $effectiveProvider = $this->provider
            ?? new CertPlWarningListProvider($this->pdo ?? FallbackPdoResolver::resolveDefaultConnection());
        $parsed = $effectiveProvider->parseDomainsPayload($rawContent);
        if ($parsed === []) {
            throw new InvalidArgumentException('No valid domain names found in uploaded CERT Polska feed.');
        }

        return $effectiveProvider->syncFromPayload($rawContent);
    }

    /** @param array<string, mixed> $uploadedFiles */
    private function extractRawContent(string $inlinePayload, array $uploadedFiles): string
    {
        $file = $uploadedFiles['feed_file'] ?? null;
        if ($file instanceof UploadedFileInterface && $file->getError() === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo((string) ($file->getClientFilename() ?? 'domains.txt'), PATHINFO_EXTENSION));
            if ($ext !== '' && !in_array($ext, ['txt', 'json', 'csv'], true)) {
                throw new InvalidArgumentException('Unsupported feed file extension. Expected .txt or .json.');
            }
            return trim((string) $file->getStream());
        }

        return trim($inlinePayload);
    }
}
