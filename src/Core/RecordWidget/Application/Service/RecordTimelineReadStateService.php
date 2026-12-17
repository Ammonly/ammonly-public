<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordWidget\Domain\Repository\RecordTimelineReadRepositoryInterface;
use App\Core\RecordWidget\Infrastructure\Repository\SqlRecordTimelineReadRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Manages per-module, per-record, per-user timeline read watermarks stored in dedicated
 * `{records_table}_reads` companion tables (`record_id`, `user_id`, `last_read_at`).
 */
final readonly class RecordTimelineReadStateService
{
    private string $defaultPrefix;
    private RecordTimelineReadRepositoryInterface $repository;

    public function __construct(
        ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        ?RecordTimelineReadRepositoryInterface $repository = null,
    ) {
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
        $this->repository = $repository ?? new SqlRecordTimelineReadRepository($pdo);
    }

    public function getLastReadAt(
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $tablePrefix = null,
    ): ?string {
        $mod = $this->normalizeModule($moduleName);
        if ($mod === '' || $recordId <= 0 || $userId <= 0) {
            return null;
        }

        return $this->repository->fetchWatermark($this->resolvePrefix($tablePrefix), $mod, $recordId, $userId);
    }

    public function markRead(
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $tablePrefix = null,
        ?string $explicitTimestamp = null,
    ): ?string {
        $mod = $this->normalizeModule($moduleName);
        if ($mod === '' || $recordId <= 0 || $userId <= 0) {
            return null;
        }
        $stamp = $this->resolveEffectiveWriteTimestamp($explicitTimestamp);

        return $this->repository->upsertWatermark($this->resolvePrefix($tablePrefix), $mod, $recordId, $userId, $stamp);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array{
     *     entries: list<array<string, mixed>>,
     *     unread_count: int,
     *     last_read_at: ?string,
     *     max_recorded_at: ?string
     * }
     */
    public function annotateEntries(array $entries, ?string $lastReadAt, int $actorUserId): array
    {
        $normWatermark = $lastReadAt !== null ? $this->normalizeComparableTimestamp($lastReadAt) : null;
        $unreadCount = 0;
        $maxRecordedAt = null;

        foreach ($entries as &$entry) {
            $isOwn = $this->isOwnActivity($entry, $actorUserId);
            $rawStamp = (string) ($entry['activity_recorded_at'] ?? $entry['occurred_at'] ?? '');
            $normEntryStamp = $this->normalizeComparableTimestamp($rawStamp);
            if ($normEntryStamp !== '' && ($maxRecordedAt === null || strcmp($normEntryStamp, $maxRecordedAt) > 0)) {
                $maxRecordedAt = $normEntryStamp;
            }

            $isUnread = !$isOwn
                && $normEntryStamp !== ''
                && ($normWatermark === null || strcmp($normEntryStamp, $normWatermark) > 0);
            $entry['is_own_activity'] = $isOwn;
            $entry['is_unread'] = $isUnread;
            if ($isUnread) {
                $unreadCount++;
            }
        }
        unset($entry);

        return [
            'entries'         => $entries,
            'unread_count'    => $unreadCount,
            'last_read_at'    => $lastReadAt,
            'max_recorded_at' => $maxRecordedAt,
        ];
    }

    /** @param array<string, mixed> $entry */
    private function isOwnActivity(array $entry, int $actorUserId): bool
    {
        if ($actorUserId <= 0) {
            return false;
        }
        $type = strtolower(trim((string) ($entry['type'] ?? '')));
        $authorId = (int) ($entry['created_by_id'] ?? $entry['author_id'] ?? 0);
        if ($type === 'email') {
            $direction = strtolower(trim((string) ($entry['direction'] ?? '')));

            return $direction === 'outbound' && $authorId === $actorUserId;
        }

        return $authorId === $actorUserId;
    }

    private function resolveEffectiveWriteTimestamp(?string $explicitTimestamp): string
    {
        $tz = new DateTimeZone(date_default_timezone_get());
        $nowLocal = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s.u');
        if ($explicitTimestamp === null || trim($explicitTimestamp) === '') {
            return $nowLocal;
        }
        $normExplicit = $this->normalizeComparableTimestamp($explicitTimestamp);

        return ($normExplicit !== '' && strcmp($normExplicit, $nowLocal) > 0) ? $normExplicit : $nowLocal;
    }

    public function normalizeComparableTimestamp(string $raw): string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return '';
        }
        $usec = '000000';
        if (preg_match('/\.(\d{1,6})/', $clean, $m) === 1) {
            $usec = str_pad($m[1], 6, '0');
            $clean = (string) preg_replace('/\.\d{1,6}/', '', $clean, 1);
        }
        $tz = new DateTimeZone(date_default_timezone_get());
        $ts = strtotime($clean);

        return $ts !== false
            ? ((new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d H:i:s') . '.' . $usec)
            : '';
    }

    private function normalizeModule(string $moduleName): string
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            $clean = explode('.', $clean, 2)[1];
        }

        return preg_match('/^[a-z0-9_]{1,64}$/', $clean) === 1 ? $clean : '';
    }

    private function resolvePrefix(?string $candidate): string
    {
        $trimmed = $candidate !== null ? trim($candidate) : '';

        return TierRegistry::isValidPrefix($trimmed) ? $trimmed : $this->defaultPrefix;
    }
}
