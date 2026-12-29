<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain model representing a point-in-time version snapshot of a Document.
 *
 * @package App\Modules\Workspace\Desk\Documents\Domain\Model
 */
final readonly class DocumentVersion
{
    /**
     * DocumentVersion constructor.
     *
     * @param int                  $id            Unique version record identifier.
     * @param int                  $documentId    Parent document record identifier.
     * @param string               $versionNumber Semantic version string (e.g. 1.0, 1.1, 2.0).
     * @param string               $versionType   Version increment type: initial, minor, major.
     * @param string|null          $versionTag    Optional semantic tag or milestone name.
     * @param string|null          $changeSummary Detailed description of changes made in this version.
     * @param array<string, mixed> $snapshotData  Full JSON serialized document snapshot.
     * @param bool                 $isCurrent     Whether this is the currently active version.
     * @param int                  $createdBy     User identifier who authored the revision.
     * @param string               $createdAt     Version timestamp.
     */
    public function __construct(
        public int $id,
        public int $documentId,
        public string $versionNumber,
        public string $versionType = 'minor',
        public ?string $versionTag = null,
        public ?string $changeSummary = null,
        public array $snapshotData = [],
        public bool $isCurrent = false,
        public int $createdBy = 1,
        public string $createdAt = '',
    ) {
    }

    /**
     * Extracts a specific field value from the snapshot data.
     *
     * @param string $field Key of the field to retrieve.
     * @param mixed  $default Fallback value if field is not present in snapshot.
     * @return mixed Field value from snapshot or default.
     */
    public function getSnapshotField(string $field, mixed $default = null): mixed
    {
        return $this->snapshotData[$field] ?? $default;
    }
}
