<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Cms\Start\Pages\Infrastructure\Repository\SqlContentVersionRepository;

/**
 * Application service orchestrating immutable content version listing, snapshots, and restores.
 *
 * @package App\Modules\Cms\Start\Pages\Application\Service
 */
final readonly class ContentVersionManagerService
{
    private const int DEFAULT_RETENTION_LIMIT = 25;

    private const array ENTITY_TYPE_MAP = [
        'cms_pages'      => 'shop_page',
        'pages'           => 'shop_page',
        'layout_widgets'  => 'layout_widget',
        'categories'      => 'category',
        'cms_categories' => 'cms_category',
    ];

    public static function resolveEntityType(string $moduleName): ?string
    {
        return self::ENTITY_TYPE_MAP[strtolower(trim($moduleName))] ?? null;
    }

    public function __construct(
        private SqlContentVersionRepository $versionRepository,
        private ?UniversalCrudServiceInterface $crudService = null,
    ) {
    }

    /**
     * Lists version snapshots for a CMS entity record.
     *
     * @return list<array<string, mixed>>
     */
    public function listVersions(string $entityType, int $entityId): array
    {
        if ($entityId <= 0 || trim($entityType) === '') {
            return [];
        }

        return $this->versionRepository->findVersionHistory($entityType, $entityId);
    }

    /**
     * Captures a new immutable snapshot when content hash changed since latest revision.
     *
     * @param array<string, mixed> $snapshotData
     */
    public function captureSnapshot(
        string $entityType,
        int $entityId,
        array $snapshotData,
        int $actorUserId,
        ?string $note = null,
    ): int {
        $encoded = json_encode($snapshotData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $hash = substr(hash('sha256', $encoded), 0, 40);
        $latest = $this->versionRepository->findLatestVersion($entityType, $entityId);
        if (is_array($latest) && ($latest['sha1_hash'] ?? '') === $hash) {
            return (int) ($latest['version_number'] ?? 1);
        }

        $nextVersion = is_array($latest) ? ((int) ($latest['version_number'] ?? 0) + 1) : 1;
        $this->versionRepository->insertVersion(
            $entityType,
            $entityId,
            $nextVersion,
            $note !== null && trim($note) !== '' ? trim($note) : null,
            $hash,
            $encoded,
            max(1, $actorUserId)
        );
        $this->pruneHistory($entityType, $entityId);

        return $nextVersion;
    }

    /**
     * Restores a previous content snapshot onto the target module record via UniversalCrudService.
     *
     * @return array<string, mixed>|null Restored version metadata, or null if version not found/mismatched.
     */
    public function restoreVersion(
        string $moduleName,
        string $entityType,
        int $recordId,
        int $versionId,
        PermissionContext $context,
        ?string $level = null,
        string $note = '',
    ): ?array {
        $version = $this->versionRepository->findVersionById($versionId);
        if ($version === null
            || (string) ($version['entity_type'] ?? '') !== $entityType
            || (int) ($version['entity_id'] ?? 0) !== $recordId
        ) {
            return null;
        }
        $snapshot = is_array($version['snapshot_data'] ?? null) ? $version['snapshot_data'] : [];
        if ($snapshot === [] || $this->crudService === null) {
            return null;
        }

        $current = $this->crudService instanceof UniversalCrudService
            ? $this->crudService->read($moduleName, $recordId, $context, $level)
            : $this->crudService->read($moduleName, $recordId, $context);
        $this->captureSnapshot(
            $entityType,
            $recordId,
            $this->extractRestorableFields($current),
            $context->actorUserId,
            'Auto-backup before restore to v' . (int) ($version['version_number'] ?? 1)
        );

        $restorePayload = $this->extractRestorableFields($snapshot);
        if ($level !== null && $level !== '') {
            $restorePayload['_level'] = $level;
        }
        $this->crudService->update($moduleName, $recordId, $restorePayload, $context);
        if ($note !== '') {
            $this->captureSnapshot(
                $entityType,
                $recordId,
                $this->extractRestorableFields($snapshot),
                $context->actorUserId,
                $note
            );
        }

        return [
            'restored_version_id'     => $versionId,
            'restored_version_number' => (int) ($version['version_number'] ?? 1),
            'restored_fields'         => array_keys($this->extractRestorableFields($snapshot)),
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function extractRestorableFields(array $source): array
    {
        $allowed = ['title', 'subtitle', 'excerpt', 'content', 'meta_title', 'meta_description', 'content_html'];
        $out = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $source) && is_scalar($source[$key])) {
                $out[$key] = (string) $source[$key];
            }
        }

        return $out;
    }

    private function pruneHistory(string $entityType, int $entityId): void
    {
        $unlocked = $this->versionRepository->findUnlockedVersionIds($entityType, $entityId);
        if (count($unlocked) <= self::DEFAULT_RETENTION_LIMIT) {
            return;
        }
        $excess = array_slice($unlocked, self::DEFAULT_RETENTION_LIMIT);
        $this->versionRepository->deleteUnlockedVersionsByIds($excess);
    }
}
