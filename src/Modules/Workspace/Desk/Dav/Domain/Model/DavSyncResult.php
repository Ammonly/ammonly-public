<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * DAV Synchronization Result DTO.
 *
 * Tracks counters and status messages for batch synchronization runs.
 *
 * @package App\Modules\Workspace\Desk\Dav\Domain\Model
 */
final class DavSyncResult
{
    /**
     * DavSyncResult constructor.
     *
     * @param int $createdCount Number of newly created local or remote records.
     * @param int $updatedCount Number of modified records updated.
     * @param int $deletedCount Number of deleted records purged.
     * @param int $skippedCount Number of unmodified records skipped.
     * @param array<int, string> $errors Collection of encountered error messages.
     */
    public function __construct(
        public int $createdCount = 0,
        public int $updatedCount = 0,
        public int $deletedCount = 0,
        public int $skippedCount = 0,
        public array $errors = []
    ) {
    }

    /**
     * Records an error message into the result collection.
     *
     * @param string $error Error description text.
     * @return void
     */
    public function addError(string $error): void
    {
        $this->errors[] = $error;
    }

    /**
     * Returns a human-readable summary message.
     *
     * @return string Formatted execution summary.
     */
    public function toSummary(): string
    {
        return sprintf(
            'Created: %d, Updated: %d, Deleted: %d, Skipped: %d, Errors: %d',
            $this->createdCount,
            $this->updatedCount,
            $this->deletedCount,
            $this->skippedCount,
            count($this->errors)
        );
    }
}
