<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Documents\Domain\Exception\DocumentNotFoundException;
use App\Modules\Workspace\Desk\Documents\Domain\Model\DocumentVersion;
use App\Modules\Workspace\Desk\Documents\Domain\Repository\DocumentVersionRepositoryInterface;
use App\Modules\Workspace\Desk\Documents\Infrastructure\Repository\SqlDocumentVersionRepository;
use PDO;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Service managing document lifecycle versioning, snapshots, and rollback.
 *
 * @package App\Modules\Workspace\Desk\Documents\Application\Service
 */
final readonly class DocumentVersioningService
{
    private const string TRANSLATION_CATEGORY = 'app';

    private DocumentVersionRepositoryInterface $repository;

    public function __construct(
        PDO|DocumentVersionRepositoryInterface $source,
        ?string $documentsPrefix = null,
        private ?TranslatorInterface $translator = null,
    ) {
        $this->repository = $source instanceof DocumentVersionRepositoryInterface
            ? $source
            : new SqlDocumentVersionRepository($source, $documentsPrefix);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function createInitialVersion(int $documentId, array $data, int $userId = 1): DocumentVersion
    {
        return $this->repository->insertVersion(
            $documentId,
            '1.0',
            $data,
            $userId,
            [
                'type'    => 'initial',
                'tag'     => $this->translate('documents.version.initial_tag', 'Version 1.0'),
                'summary' => $this->translate(
                    'documents.version.initial_summary',
                    'Document created (initial version)'
                ),
            ]
        );
    }

    /**
     * @throws DocumentNotFoundException
     */
    public function createNewVersion(
        int $documentId,
        string $versionType = 'minor',
        ?string $versionTag = null,
        ?string $changeNotes = null,
        int $userId = 1,
    ): DocumentVersion {
        return $this->repository->createNextVersionTransactionally(
            $documentId,
            $userId,
            fn(string $currentVer): string => $this->computeNextVersion($currentVer, $versionType),
            ['type' => $versionType, 'tag' => $versionTag, 'summary' => $changeNotes]
        );
    }

    /**
     * @throws DocumentNotFoundException
     */
    public function rollbackToVersion(int $documentId, int $versionId, int $userId = 1): DocumentVersion
    {
        $found = $this->repository->findVersionSnapshotOrFail($documentId, $versionId);
        $snapshot = $found['snapshot'];
        $targetVer = $found['version_number'];

        $restoredFields = [
            'document_name' => $snapshot['document_name'] ?? $this->translate('documents.default_name', 'Document'),
            'description'   => $snapshot['description'] ?? null,
            'expiry_date'   => $snapshot['expiry_date'] ?? null,
            'link_url'      => $snapshot['link_url'] ?? null,
            'extension'     => $snapshot['extension'] ?? null,
        ];
        $tag = $this->translate(
            'documents.version.rollback_tag',
            "Rollback to {$targetVer}",
            ['version' => $targetVer]
        );
        $summary = $this->translate(
            'documents.version.rollback_summary',
            "Restored version {$targetVer}",
            ['version' => $targetVer]
        );

        return $this->repository->restoreDocumentFieldsAndRecordRollback(
            $documentId,
            $restoredFields,
            fn(): DocumentVersion => $this->createNewVersion($documentId, 'minor', $tag, $summary, $userId)
        );
    }

    /**
     * @return array<DocumentVersion>
     */
    public function getVersionHistory(int $documentId): array
    {
        return $this->repository->findVersionHistory($documentId);
    }

    public function computeNextVersion(string $current, string $type): string
    {
        $parts = explode('.', $current);
        $major = isset($parts[0]) && is_numeric($parts[0]) ? (int) $parts[0] : 1;
        $minor = isset($parts[1]) && is_numeric($parts[1]) ? (int) $parts[1] : 0;

        return $type === 'major'
            ? ($major + 1) . '.0'
            : $major . '.' . ($minor + 1);
    }

    /**
     * @param array<string, int|float|string|bool> $params
     */
    private function translate(string $key, string $default, array $params = []): string
    {
        if ($this->translator === null) {
            return $default;
        }
        $translated = $this->translator->translate($key, $params, self::TRANSLATION_CATEGORY);

        return ($translated !== '' && $translated !== $key) ? $translated : $default;
    }
}
