<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Start\Notifications\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Start\Notifications\Domain\Repository\NotificationFeedRepositoryInterface;
use App\Modules\Panel\Start\Notifications\Infrastructure\Repository\SqlNotificationFeedRepository;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use DateTimeImmutable;
use Exception;

/**
 * Evaluates active, schedule-filtered, audience-scoped, and locale-matched tier notifications,
 * including per-user Bell read-state tracking and interactive Bell drawer formatting.
 */
final readonly class ActiveNotificationFeedService
{
    public function __construct(
        private NotificationFeedRepositoryInterface $repository,
    ) {
    }

    /**
     * Returns active notifications matching channel (`banner` or `bell`), publish schedule, language, and audience.
     *
     * @return list<array<string, mixed>>
     */
    public function getActiveNotifications(
        string $channel = 'banner',
        string $languageCode = '*',
        bool $isAuthenticated = false,
        ?int $userId = null,
        ?DateTimeImmutable $now = null,
        string $identitySpace = 'staff',
    ): array {
        $effectiveNow = $now ?? new DateTimeImmutable();
        $normLang = $this->normalizeLocale($languageCode);
        $rows = $this->repository->fetchActiveRows($normLang);
        $userReadMap = ($userId !== null && $userId > 0 && $this->repository instanceof SqlNotificationFeedRepository)
            ? $this->repository->fetchReadRecordMapForUser($userId)
            : [];
        $matched = [];

        foreach ($rows as $row) {
            if (
                !$this->matchesChannel($row, $channel)
                || !$this->matchesLanguage($row, $normLang)
                || !$this->matchesPublishWindow($row, $effectiveNow)
                || !$this->matchesViewAccess($row, $isAuthenticated, $userId, $identitySpace)
            ) {
                continue;
            }
            $rowId = (int) ($row['id'] ?? 0);
            if ($rowId > 0 && isset($userReadMap[$rowId])) {
                $row['is_read'] = 1;
            }
            $matched[] = $row;
        }

        return $matched;
    }

    /**
     * Counts unread active notifications targeted at the topbar bell channel (`bell` or `both`).
     */
    public function countUnreadBellNotifications(
        string $languageCode = '*',
        bool $isAuthenticated = false,
        ?int $userId = null,
        ?DateTimeImmutable $now = null,
        string $identitySpace = 'staff',
    ): int {
        $items = $this->getActiveNotifications('bell', $languageCode, $isAuthenticated, $userId, $now, $identitySpace);
        $unread = 0;
        foreach ($items as $row) {
            if ((int) ($row['is_read'] ?? 0) === 0) {
                ++$unread;
            }
        }

        return $unread;
    }

    /**
     * Returns formatted Bell drawer notifications for an authenticated user (unread first).
     *
     * @return list<array<string, mixed>>
     */
    public function getBellDrawerItems(
        string $languageCode,
        int $userId,
        int $limit = 25,
        ?DateTimeImmutable $now = null,
    ): array {
        if ($userId <= 0) {
            return [];
        }
        $clamped = max(1, min(50, $limit));
        $rows = $this->getActiveNotifications('bell', $languageCode, true, $userId, $now);
        usort($rows, static function (array $a, array $b): int {
            $aRead = (int) ($a['is_read'] ?? 0) === 0 ? 0 : 1;
            $bRead = (int) ($b['is_read'] ?? 0) === 0 ? 0 : 1;
            if ($aRead !== $bRead) {
                return $aRead <=> $bRead;
            }

            return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
        });

        $formatted = [];
        foreach (array_slice($rows, 0, $clamped) as $row) {
            $formatted[] = $this->formatBellItem($row);
        }

        return $formatted;
    }

    /**
     * Marks a single Bell notification as read for `$userId` (enforcing strict BOLA visibility).
     */
    public function markBellNotificationRead(
        int $notificationId,
        int $userId,
        string $languageCode = '*',
        ?DateTimeImmutable $now = null,
    ): bool {
        if ($notificationId <= 0 || $userId <= 0 || !$this->repository instanceof SqlNotificationFeedRepository) {
            return false;
        }

        $visible = $this->getActiveNotifications('bell', $languageCode, true, $userId, $now);
        foreach ($visible as $row) {
            if ((int) ($row['id'] ?? 0) === $notificationId) {
                return $this->repository->markVisibleRowReadForUser($row, $userId);
            }
        }

        return false;
    }

    /**
     * Marks all unread visible Bell notifications as read for `$userId`.
     */
    public function markAllBellNotificationsRead(
        int $userId,
        string $languageCode = '*',
        ?DateTimeImmutable $now = null,
    ): int {
        if ($userId <= 0 || !$this->repository instanceof SqlNotificationFeedRepository) {
            return 0;
        }

        $visible = $this->getActiveNotifications('bell', $languageCode, true, $userId, $now);
        $marked = 0;
        foreach ($visible as $row) {
            if ((int) ($row['is_read'] ?? 0) === 0 && $this->repository->markVisibleRowReadForUser($row, $userId)) {
                ++$marked;
            }
        }

        return $marked;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatBellItem(array $row): array
    {
        $type = strtolower(trim((string) ($row['type'] ?? 'info')));
        $rawUrl = isset($row['target_url']) && is_string($row['target_url']) ? $row['target_url'] : null;
        $safeUrl = QueueJobExecutionResult::sanitizeRelativeUrl($rawUrl);
        $rawCta = trim((string) ($row['cta_label'] ?? ''));
        $ctaLabel = $rawCta !== '' ? $rawCta : 'Open';

        return [
            'id'          => (int) ($row['id'] ?? 0),
            'title'       => (string) ($row['title'] ?? ''),
            'message'     => (string) ($row['message'] ?? ''),
            'type'        => $type,
            'pill_text'   => trim((string) ($row['pill_text'] ?? '')),
            'target_url'  => $safeUrl,
            'cta_label'   => $ctaLabel,
            'is_download' => $safeUrl !== null && str_starts_with($safeUrl, '/pdf/queue/download/'),
            'is_read'     => (int) ($row['is_read'] ?? 0) === 1,
            'icon_class'  => $this->resolveTypeIcon($type),
            'badge_color' => $this->resolveTypeColor($type),
            'created_at'  => (string) ($row['created_at'] ?? ''),
        ];
    }

    private function resolveTypeIcon(string $type): string
    {
        return match ($type) {
            'success'           => 'bi-check-circle-fill',
            'warning'           => 'bi-exclamation-triangle-fill',
            'danger', 'error'   => 'bi-exclamation-octagon-fill',
            'security'          => 'bi-shield-exclamation',
            'promo'             => 'bi-megaphone-fill',
            'mention'           => 'bi-at',
            'workflow'          => 'bi-diagram-3-fill',
            default             => 'bi-info-circle-fill',
        };
    }

    private function resolveTypeColor(string $type): string
    {
        return match ($type) {
            'success'           => 'success',
            'warning'           => 'warning',
            'danger', 'error',
            'security'          => 'danger',
            'mention', 'promo'  => 'primary',
            default             => 'info',
        };
    }

    /** @param array<string, mixed> $row */
    private function matchesChannel(array $row, string $requestedChannel): bool
    {
        $mode = strtolower(trim((string) ($row['display_mode'] ?? 'banner')));
        if ($mode === '') {
            $mode = 'banner';
        }

        return match (strtolower(trim($requestedChannel))) {
            'banner' => in_array($mode, ['banner', 'both'], true),
            'bell'   => in_array($mode, ['bell', 'both'], true),
            default  => true,
        };
    }

    /** @param array<string, mixed> $row */
    private function matchesLanguage(array $row, string $normLang): bool
    {
        $rowLang = $this->normalizeLocale((string) ($row['language_code'] ?? '*'));

        return $rowLang === '*' || $normLang === '*' || $rowLang === $normLang;
    }

    /** @param array<string, mixed> $row */
    private function matchesPublishWindow(array $row, DateTimeImmutable $now): bool
    {
        return $this->isBoundarySatisfied($row['publish_up'] ?? null, $now, true)
            && $this->isBoundarySatisfied($row['publish_down'] ?? null, $now, false);
    }

    private function isBoundarySatisfied(mixed $rawDate, DateTimeImmutable $now, bool $isStart): bool
    {
        if (!is_string($rawDate) || trim($rawDate) === '') {
            return true;
        }

        try {
            $parsed = new DateTimeImmutable(trim($rawDate));

            return $isStart ? $now >= $parsed : $now <= $parsed;
        } catch (Exception $e) {
            error_log('[ActiveNotificationFeedService] Invalid schedule date: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $row */
    private function matchesViewAccess(
        array $row,
        bool $isAuthenticated,
        ?int $userId,
        string $identitySpace = 'staff',
    ): bool {
        $access = strtolower(trim((string) ($row['view_access'] ?? 'guest')));
        $isStaffSpace = strtolower(trim($identitySpace)) === 'staff';

        return match ($access) {
            '', 'guest', 'all'        => true,
            'guest_only'              => !$isAuthenticated,
            'public', 'authenticated' => $isAuthenticated,
            'private'                 => $isStaffSpace
                && $isAuthenticated
                && $userId !== null
                && $userId > 0
                && $this->isOwnerOrCoOwner($row, $userId),
            default                   => false,
        };
    }

    /** @param array<string, mixed> $row */
    private function isOwnerOrCoOwner(array $row, int $userId): bool
    {
        if (isset($row['owner']) && (int) $row['owner'] === $userId) {
            return true;
        }
        $rawCoOwners = $row['co_owners'] ?? null;
        if (is_string($rawCoOwners) && trim($rawCoOwners) !== '') {
            $decoded = json_decode($rawCoOwners, true);
            if (is_array($decoded)) {
                $ids = array_map(static fn(mixed $v): int => is_scalar($v) ? (int) $v : -1, $decoded);

                return in_array($userId, $ids, true);
            }
        }

        return false;
    }

    private function normalizeLocale(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '' || $clean === '*') {
            return '*';
        }
        if (str_contains($clean, '_') || str_contains($clean, '-')) {
            $clean = substr($clean, 0, 2);
        }

        return preg_match('/^[a-z]{2}$/', $clean) === 1 ? $clean : '*';
    }
}
