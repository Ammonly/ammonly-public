<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Notifications\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Admin\Notifications\Domain\Repository\NotificationFeedRepositoryInterface;
use DateTimeImmutable;
use Exception;

/**
 * Evaluates active, schedule-filtered, audience-scoped, and locale-matched tier notifications.
 */
final readonly class ActiveNotificationFeedService
{
    public function __construct(
        private NotificationFeedRepositoryInterface $repository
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
        string $identitySpace = 'staff'
    ): array {
        $effectiveNow = $now ?? new DateTimeImmutable();
        $normLang = $this->normalizeLocale($languageCode);
        $rows = $this->repository->fetchActiveRows($normLang);
        $matched = [];

        foreach ($rows as $row) {
            if (!$this->matchesChannel($row, $channel)) {
                continue;
            }
            if (!$this->matchesLanguage($row, $normLang)) {
                continue;
            }
            if (!$this->matchesPublishWindow($row, $effectiveNow)) {
                continue;
            }
            if (!$this->matchesViewAccess($row, $isAuthenticated, $userId, $identitySpace)) {
                continue;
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
        string $identitySpace = 'staff'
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
     * @param array<string, mixed> $row
     */
    private function matchesChannel(array $row, string $requestedChannel): bool
    {
        $mode = strtolower(trim((string) ($row['display_mode'] ?? 'banner')));
        if ($mode === '') {
            $mode = 'banner';
        }
        $target = strtolower(trim($requestedChannel));

        return match ($target) {
            'banner' => in_array($mode, ['banner', 'both'], true),
            'bell'   => in_array($mode, ['bell', 'both'], true),
            default  => true,
        };
    }

    /**
     * @param array<string, mixed> $row
     */
    private function matchesLanguage(array $row, string $normLang): bool
    {
        $rowLang = $this->normalizeLocale((string) ($row['language_code'] ?? '*'));
        if ($rowLang === '*' || $normLang === '*') {
            return true;
        }

        return $rowLang === $normLang;
    }

    /**
     * @param array<string, mixed> $row
     */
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

    /**
     * @param array<string, mixed> $row
     */
    private function matchesViewAccess(
        array $row,
        bool $isAuthenticated,
        ?int $userId,
        string $identitySpace = 'staff'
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

    /**
     * @param array<string, mixed> $row
     */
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
