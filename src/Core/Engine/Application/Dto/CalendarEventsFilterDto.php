<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenEmpty;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated query DTO for calendar event fetching (`GET /api/v1/engine/{module}/calendar-events`).
 *
 * Supports 1000+ user scope modes (`me`, `team`, `all`, `selected` with capped `<= 50` IDs),
 * activity `event_types`, logical/explicit `statuses`, and BOLA-checked `regarding_ref` (`{module}:{id}`).
 */
final readonly class CalendarEventsFilterDto
{
    public const string SCOPE_ME = 'me';
    public const string SCOPE_TEAM = 'team';
    public const string SCOPE_ALL = 'all';
    public const string SCOPE_SELECTED = 'selected';

    public const int MAX_USER_IDS = 50;
    public const int MAX_FILTER_TOKENS = 20;

    private const array VALID_SCOPES = [
        self::SCOPE_ME,
        self::SCOPE_TEAM,
        self::SCOPE_ALL,
        self::SCOPE_SELECTED,
    ];

    public function __construct(
        #[Data('start')]
        #[Length(max: 40, skipOnEmpty: new WhenEmpty())]
        public ?string $start = null,
        #[Data('end')]
        #[Length(max: 40, skipOnEmpty: new WhenEmpty())]
        public ?string $end = null,
        #[Data('filter_id')]
        #[Integer(min: 0, max: 2_147_483_647, skipOnEmpty: new WhenEmpty())]
        public int|string|null $filterId = null,
        #[Data('user_scope')]
        #[In(self::VALID_SCOPES, skipOnEmpty: new WhenEmpty())]
        public ?string $userScope = null,
        #[Data('user_ids')]
        public array|string|null $userIds = null,
        #[Data('user_id')]
        public int|string|null $userId = null,
        #[Data('event_types')]
        public array|string|null $eventTypes = null,
        #[Data('statuses')]
        public array|string|null $statuses = null,
        #[Data('regarding_ref')]
        #[Length(max: 80, skipOnEmpty: new WhenEmpty())]
        public ?string $regardingRef = null,
        #[Data('regarding')]
        #[Length(max: 80, skipOnEmpty: new WhenEmpty())]
        public ?string $regarding = null,
        #[Data('parent_module')]
        #[Length(max: 64, skipOnEmpty: new WhenEmpty())]
        public ?string $parentModule = null,
        #[Data('date_start_field')]
        #[Length(max: 64, skipOnEmpty: new WhenEmpty())]
        public ?string $dateStartField = null,
        #[Data('relation_field')]
        #[Length(max: 64, skipOnEmpty: new WhenEmpty())]
        public ?string $relationField = null,
        #[Data('timezone')]
        #[Length(max: 64, skipOnEmpty: new WhenEmpty())]
        public ?string $timezone = null,
    ) {
    }

    public function resolvedStart(): string
    {
        $clean = str_replace('T', ' ', trim((string) ($this->start ?? '')));

        return $clean !== '' ? $clean : date('Y-m-01 00:00:00');
    }

    public function resolvedEnd(): string
    {
        $clean = str_replace('T', ' ', trim((string) ($this->end ?? '')));

        return $clean !== '' ? $clean : date('Y-m-t 23:59:59');
    }

    public function resolvedFilterId(): ?int
    {
        if (is_numeric($this->filterId) && (int) $this->filterId > 0) {
            return (int) $this->filterId;
        }

        return null;
    }

    public function rawUserIdsString(): ?string
    {
        if (is_array($this->userIds)) {
            return implode(',', array_map('strval', array_filter($this->userIds, 'is_scalar')));
        }
        $candidate = $this->userIds ?? $this->userId;
        $trimmed = $candidate !== null ? trim((string) $candidate) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    public function isExplicitEmptySelection(): bool
    {
        $raw = $this->rawUserIdsString();
        if ($raw === 'none' || $raw === '0') {
            return true;
        }

        return $this->resolvedUserScope() === self::SCOPE_SELECTED && $this->resolvedSelectedUserIds() === [];
    }

    public function resolvedUserScope(): string
    {
        $explicit = strtolower(trim((string) ($this->userScope ?? '')));
        if (in_array($explicit, self::VALID_SCOPES, true)) {
            return $explicit;
        }
        $raw = $this->rawUserIdsString();
        if ($raw === null) {
            return self::SCOPE_ME;
        }

        return $raw === 'all' ? self::SCOPE_ALL : self::SCOPE_SELECTED;
    }

    /** @return list<int> */
    public function resolvedSelectedUserIds(): array
    {
        $raw = $this->rawUserIdsString();
        if ($raw === null || $raw === '' || $raw === 'all' || $raw === 'none' || $raw === '0') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $trimmed = trim($part);
            if (preg_match('/^[1-9]\d{0,9}$/', $trimmed) === 1) {
                $ids[] = (int) $trimmed;
            }
            if (count($ids) >= self::MAX_USER_IDS) {
                break;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @return list<string> */
    public function resolvedEventTypes(): array
    {
        return self::parseSafeCodeList($this->eventTypes);
    }

    /** @return list<string> */
    public function resolvedStatuses(): array
    {
        $tokens = self::parseSafeCodeList($this->statuses);
        $expanded = [];
        foreach ($tokens as $token) {
            if ($token === 'open') {
                array_push($expanded, 'planned', 'confirmed', 'in_progress', 'overdue', 'postponed');
            } elseif ($token === 'done') {
                $expanded[] = 'completed';
            } elseif ($token !== 'all') {
                $expanded[] = $token;
            }
        }

        return array_values(array_unique($expanded));
    }

    /** @return array{module: string, id: int, ref: string}|null */
    public function resolvedRegardingTarget(): ?array
    {
        $raw = trim((string) ($this->regardingRef ?? $this->regarding ?? ''));
        if ($raw === '' || preg_match('/^([a-z0-9_]{2,48}):([1-9]\d{0,9})$/', strtolower($raw), $m) !== 1) {
            return null;
        }

        return [
            'module' => $m[1],
            'id'     => (int) $m[2],
            'ref'    => $m[1] . ':' . (int) $m[2],
        ];
    }

    public function hasScopedProjectionHints(): bool
    {
        return ($this->parentModule !== null && trim($this->parentModule) !== '')
            || ($this->dateStartField !== null && trim($this->dateStartField) !== '')
            || ($this->relationField !== null && trim($this->relationField) !== '');
    }

    /** @return list<string> */
    private static function parseSafeCodeList(array|string|null $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $items = explode(',', $raw);
        }

        $out = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $code = strtolower(trim((string) $item));
            if (preg_match('/^[a-z0-9_-]{1,32}$/', $code) === 1) {
                $out[] = $code;
            }
            if (count($out) >= self::MAX_FILTER_TOKENS) {
                break;
            }
        }

        return array_values(array_unique($out));
    }
}
