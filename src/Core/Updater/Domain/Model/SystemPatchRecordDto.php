<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable domain model representing a single manual hotfix row from `{prefix}core_system_patches`.
 *
 * @package App\Core\Updater\Domain\Model
 */
final readonly class SystemPatchRecordDto
{
    /**
     * @param list<string> $touchedFiles
     * @param list<array{step: string, message: string, timestamp: string}> $executionLog
     */
    public function __construct(
        public int $id,
        public string $patchId,
        public string $title,
        public string $sourceType,
        public ?string $sourceReference,
        public ?int $packageSizeBytes,
        public ?string $packageChecksum,
        public ?string $signingKeyId,
        public ?string $appliedOnVersion,
        public string $status,
        public ?string $supersededByVersion,
        public string $profile,
        public int $filesUpdated,
        public int $filesDeleted,
        public int $schemaChanges,
        public int $durationMs,
        public array $touchedFiles,
        public ?string $backupReference,
        public ?int $actorId,
        public string $appliedBy,
        public array $executionLog,
        public string $installedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            patchId: (string) ($row['patch_id'] ?? ''),
            title: (string) ($row['title'] ?? ''),
            sourceType: (string) ($row['source_type'] ?? 'manual_zip'),
            sourceReference: isset($row['source_reference']) ? (string) $row['source_reference'] : null,
            packageSizeBytes: isset($row['package_size_bytes']) ? (int) $row['package_size_bytes'] : null,
            packageChecksum: isset($row['package_checksum']) ? (string) $row['package_checksum'] : null,
            signingKeyId: isset($row['signing_key_id']) ? (string) $row['signing_key_id'] : null,
            appliedOnVersion: isset($row['applied_on_version']) ? (string) $row['applied_on_version'] : null,
            status: (string) ($row['status'] ?? 'active'),
            supersededByVersion: isset($row['superseded_by_version']) ? (string) $row['superseded_by_version'] : null,
            profile: (string) ($row['profile'] ?? 'panel'),
            filesUpdated: max(0, (int) ($row['files_updated'] ?? 0)),
            filesDeleted: max(0, (int) ($row['files_deleted'] ?? 0)),
            schemaChanges: max(0, (int) ($row['schema_changes'] ?? 0)),
            durationMs: max(0, (int) ($row['duration_ms'] ?? 0)),
            touchedFiles: self::decodeStringList($row['touched_files_json'] ?? null),
            backupReference: isset($row['backup_reference']) ? (string) $row['backup_reference'] : null,
            actorId: isset($row['actor_id']) ? (int) $row['actor_id'] : null,
            appliedBy: (string) ($row['applied_by'] ?? 'system:hotfix'),
            executionLog: self::decodeExecutionLog($row['execution_log_json'] ?? null),
            installedAt: (string) ($row['installed_at'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'                    => $this->id,
            'patch_id'              => $this->patchId,
            'title'                 => $this->title,
            'source_type'           => $this->sourceType,
            'source_reference'      => $this->sourceReference,
            'package_size_bytes'    => $this->packageSizeBytes,
            'package_checksum'      => $this->packageChecksum,
            'signing_key_id'        => $this->signingKeyId,
            'applied_on_version'    => $this->appliedOnVersion,
            'status'                => $this->status,
            'superseded_by_version' => $this->supersededByVersion,
            'profile'               => $this->profile,
            'files_updated'         => $this->filesUpdated,
            'files_deleted'         => $this->filesDeleted,
            'schema_changes'        => $this->schemaChanges,
            'duration_ms'           => $this->durationMs,
            'touched_files'         => $this->touchedFiles,
            'backup_reference'      => $this->backupReference,
            'actor_id'              => $this->actorId,
            'applied_by'            => $this->appliedBy,
            'execution_log'         => $this->executionLog,
            'installed_at'          => $this->installedAt,
        ];
    }

    /** @return list<string> */
    private static function decodeStringList(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '' || !json_validate($raw)) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }

    /** @return list<array{step: string, message: string, timestamp: string}> */
    private static function decodeExecutionLog(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '' || !json_validate($raw)) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $entry) {
            if (is_array($entry)) {
                $out[] = [
                    'step'      => (string) ($entry['step'] ?? 'step'),
                    'message'   => (string) ($entry['message'] ?? ''),
                    'timestamp' => (string) ($entry['timestamp'] ?? ''),
                ];
            }
        }

        return $out;
    }
}
