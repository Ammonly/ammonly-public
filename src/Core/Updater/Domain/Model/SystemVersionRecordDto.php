<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;

/**
 * Immutable Read Model representing a single system installation or update history entry.
 *
 * @package App\Core\Updater\Domain\Model
 */
final readonly class SystemVersionRecordDto
{
    /**
     * @param list<array{step: string, message: string, timestamp: string}> $executionLog
     */
    public function __construct(
        public int $id,
        public string $version,
        public ?string $fromVersion,
        public int $epoch,
        public string $operationType,
        public string $status,
        public string $profile,
        public ?string $packageFilename,
        public ?int $packageSizeBytes,
        public ?string $packageChecksum,
        public ?string $signingKeyId,
        public int $filesUpdated,
        public int $filesDeleted,
        public int $schemaChanges,
        public int $durationMs,
        public ?string $backupReference,
        public ?int $actorId,
        public string $appliedBy,
        public array $executionLog,
        public string $installedAt,
        public int $specialAccess = 1,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            version: trim((string) ($row['version'] ?? SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION)),
            fromVersion: self::nullableString($row['from_version'] ?? null),
            epoch: max(1, (int) ($row['epoch'] ?? 1)),
            operationType: trim((string) ($row['operation_type'] ?? 'manual_zip')),
            status: trim((string) ($row['status'] ?? 'installed')),
            profile: trim((string) ($row['profile'] ?? 'panel')),
            packageFilename: self::nullableString($row['package_filename'] ?? null),
            packageSizeBytes: isset($row['package_size_bytes']) && is_numeric($row['package_size_bytes'])
                ? (int) $row['package_size_bytes']
                : null,
            packageChecksum: self::nullableString($row['package_checksum'] ?? null),
            signingKeyId: self::nullableString($row['signing_key_id'] ?? null),
            filesUpdated: max(0, (int) ($row['files_updated'] ?? 0)),
            filesDeleted: max(0, (int) ($row['files_deleted'] ?? 0)),
            schemaChanges: max(0, (int) ($row['schema_changes'] ?? 0)),
            durationMs: max(0, (int) ($row['duration_ms'] ?? 0)),
            backupReference: self::nullableString($row['backup_reference'] ?? null),
            actorId: isset($row['actor_id']) && is_numeric($row['actor_id']) && (int) $row['actor_id'] > 0
                ? (int) $row['actor_id']
                : null,
            appliedBy: trim((string) ($row['applied_by'] ?? 'system:update')),
            executionLog: self::decodeExecutionLog($row['execution_log_json'] ?? null),
            installedAt: trim((string) ($row['installed_at'] ?? '')),
            specialAccess: (int) ($row['special_access'] ?? 1),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'version'            => $this->version,
            'from_version'       => $this->fromVersion,
            'epoch'              => $this->epoch,
            'operation_type'     => $this->operationType,
            'status'             => $this->status,
            'profile'            => $this->profile,
            'package_filename'   => $this->packageFilename,
            'package_size_bytes' => $this->packageSizeBytes,
            'package_checksum'   => $this->packageChecksum,
            'signing_key_id'     => $this->signingKeyId,
            'files_updated'      => $this->filesUpdated,
            'files_deleted'      => $this->filesDeleted,
            'schema_changes'     => $this->schemaChanges,
            'duration_ms'        => $this->durationMs,
            'backup_reference'   => $this->backupReference,
            'actor_id'           => $this->actorId,
            'applied_by'         => $this->appliedBy,
            'execution_log'      => $this->executionLog,
            'installed_at'       => $this->installedAt,
        ];
    }

    private static function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return list<array{step: string, message: string, timestamp: string}>
     */
    private static function decodeExecutionLog(mixed $rawJson): array
    {
        if (!is_string($rawJson) || trim($rawJson) === '' || !json_validate($rawJson)) {
            return [];
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return [];
        }

        $entries = [];
        foreach ($decoded as $item) {
            if (is_array($item) && isset($item['step'], $item['message'])) {
                $entries[] = [
                    'step'      => (string) $item['step'],
                    'message'   => (string) $item['message'],
                    'timestamp' => (string) ($item['timestamp'] ?? ''),
                ];
            }
        }

        return $entries;
    }
}
