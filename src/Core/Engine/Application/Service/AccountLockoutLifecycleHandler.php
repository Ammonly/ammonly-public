<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\User\Infrastructure\Repository\SqlUserRepository;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * Domain-aware CRUD lifecycle handler for Module #270 (`account_lockouts`).
 *
 * Normalizes `source_ips` JSON arrays, synchronizes `subject_id` / `login_identifier`,
 * populates unlock audit fields on status transitions, and revokes active user sessions
 * when a manual or reactivated lockout is persisted.
 */
final readonly class AccountLockoutLifecycleHandler
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * Normalizes payload fields before inserting a manual lockout record.
     *
     * @param array<string, mixed> $data  Mutated write payload.
     * @param array<string, mixed> $input Raw request input.
     */
    public function prepareCreate(ModuleMetadata $module, array &$data, array $input): void
    {
        $prefix = $this->extractPrefix($module->tableName);
        $data['source_ips'] = $this->normalizeSourceIps($data['source_ips'] ?? ($input['source_ips'] ?? null));
        $data['lockout_type'] = $this->nonEmptyString($data['lockout_type'] ?? null, 'manual_admin');
        $data['status'] = $this->nonEmptyString($data['status'] ?? null, 'active');
        $data['subject_type'] = $this->nonEmptyString(
            $data['subject_type'] ?? null,
            $this->defaultSubjectTypeForPrefix($prefix)
        );
        $data['failed_attempts_count'] = max(0, (int) ($data['failed_attempts_count'] ?? 0));
        if (empty($data['locked_at'])) {
            $data['locked_at'] = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        }

        $this->synchronizeSubjectAndIdentifier($prefix, $data);
    }

    /**
     * Normalizes payload fields before updating an existing lockout record.
     *
     * @param array<string, mixed> $data     Mutated write payload.
     * @param array<string, mixed> $input    Raw request input.
     * @param array<string, mixed> $snapshot Existing DB row snapshot.
     */
    public function enrichUpdate(
        array &$data,
        array $input,
        array $snapshot,
        ?PermissionContext $context = null
    ): void {
        if (array_key_exists('source_ips', $data) || array_key_exists('source_ips', $input)) {
            $rawIps = $input['source_ips'] ?? $data['source_ips'] ?? null;
            $data['source_ips'] = $this->normalizeSourceIps($rawIps);
        }

        if (!isset($data['status'])) {
            return;
        }

        $newStatus = (string) $data['status'];
        $oldStatus = (string) ($snapshot['status'] ?? '');
        if ($newStatus === $oldStatus) {
            return;
        }

        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        if ($newStatus === 'unlocked_by_admin') {
            $data['unlocked_at'] = $now;
            $data['unlocked_by_user_id'] = ($context !== null && $context->actorUserId > 0)
                ? $context->actorUserId
                : null;
        } elseif ($newStatus === 'active') {
            $data['unlocked_at'] = null;
            $data['unlocked_by_user_id'] = null;
            if (empty($data['locked_at'])) {
                $data['locked_at'] = $now;
            }
        }
    }

    /**
     * Revokes active sessions for the locked account when a lockout record becomes active.
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $snapshot
     */
    public function handlePostPersist(string $tableName, array $data, ?array $snapshot = null): void
    {
        $status = (string) ($data['status'] ?? $snapshot['status'] ?? '');
        $subjectId = (int) ($data['subject_id'] ?? $snapshot['subject_id'] ?? 0);
        if ($status !== 'active' || $subjectId <= 0) {
            return;
        }

        $wasAlreadyActive = $snapshot !== null && (($snapshot['status'] ?? '') === 'active');
        if ($wasAlreadyActive && !isset($data['status'])) {
            return;
        }

        $prefix = $this->extractPrefix($tableName);
        (new SqlUserRepository($this->pdo, $prefix))->revokeAllUserSessions($subjectId, false);
    }

    public function normalizeSourceIps(mixed $raw): string
    {
        if (is_array($raw)) {
            return $this->encodeCleanIpList($raw);
        }

        $str = trim((string) ($raw ?? ''));
        if ($str === '' || $str === 'null') {
            return '[]';
        }

        $decoded = json_decode($str, true);
        $fallback = preg_split('/[\s,;]+/', $str, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return is_array($decoded)
            ? $this->encodeCleanIpList($decoded)
            : (string) json_encode($fallback, JSON_UNESCAPED_UNICODE);
    }

    /** @param array<int|string, mixed> $items */
    private function encodeCleanIpList(array $items): string
    {
        $clean = array_values(array_filter(array_map('trim', array_map('strval', $items))));

        return (string) json_encode($clean, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function synchronizeSubjectAndIdentifier(string $prefix, array &$data): void
    {
        $usersTable = $prefix . 'mod_users_records';
        $subjectId = isset($data['subject_id']) ? (int) $data['subject_id'] : 0;
        $identifier = trim((string) ($data['login_identifier'] ?? ''));

        try {
            if ($subjectId > 0 && $identifier === '') {
                $stmt = $this->pdo->prepare(
                    "SELECT `username`, `email` FROM `{$usersTable}` WHERE `id` = :id LIMIT 1"
                );
                $stmt->execute([':id' => $subjectId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $data['login_identifier'] = (string) ($row['username'] ?: ($row['email'] ?? ''));
                }
            } elseif ($subjectId <= 0 && $identifier !== '') {
                $stmt = $this->pdo->prepare(
                    "SELECT `id` FROM `{$usersTable}` WHERE `username` = :u OR `email` = :e LIMIT 1"
                );
                $stmt->execute([':u' => $identifier, ':e' => $identifier]);
                $resolvedId = $stmt->fetchColumn();
                $data['subject_id'] = ($resolvedId !== false && (int) $resolvedId > 0) ? (int) $resolvedId : null;
            }
        } catch (PDOException $e) {
            error_log('[AccountLockoutLifecycleHandler] User lookup skipped: ' . $e->getMessage());
        }
    }

    private function extractPrefix(string $tableName): string
    {
        return TierRegistry::extractTablePrefix(strtolower((string) ($tableName))) ?? AppTier::panel()->prefix();
    }

    private function defaultSubjectTypeForPrefix(string $prefix): string
    {
        return match ($prefix) {
            AppTier::panel()->prefix()    => 'admin',
            AppTier::shop()->prefix()    => 'customer',
            default => 'user',
        };
    }

    private function nonEmptyString(mixed $value, string $fallback): string
    {
        $trimmed = trim((string) ($value ?? ''));
        return $trimmed !== '' ? $trimmed : $fallback;
    }
}
