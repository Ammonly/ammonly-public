<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\EmptyCondition\WhenEmpty;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated query DTO for scalable 1000+ user calendar filter lookup
 * (`GET /api/v1/engine/{module}/calendar-users`).
 *
 * Enforces bounded server-side pagination (`5..50` rows/page, default `25`), sanitized search string,
 * optional date window for fast scoped event counts, and bounded `include_ids` pinning (`<= 50` IDs).
 */
final readonly class CalendarUsersQueryDto
{
    public const int DEFAULT_LIMIT = 25;
    public const int MIN_LIMIT = 5;
    public const int MAX_LIMIT = 50;
    public const int MAX_INCLUDE_IDS = 50;

    public function __construct(
        #[Data('filter_id')]
        #[Integer(min: 0, max: 2_147_483_647, skipOnEmpty: new WhenEmpty())]
        public int|string|null $filterId = null,
        #[Data('q')]
        #[Length(max: 120, skipOnEmpty: new WhenEmpty())]
        public ?string $q = null,
        #[Data('page')]
        #[Integer(min: 1, max: 10_000, skipOnEmpty: new WhenEmpty())]
        public int|string|null $page = 1,
        #[Data('limit')]
        #[Integer(min: 1, max: 200, skipOnEmpty: new WhenEmpty())]
        public int|string|null $limit = self::DEFAULT_LIMIT,
        #[Data('start')]
        #[Length(max: 32, skipOnEmpty: new WhenEmpty())]
        public ?string $start = null,
        #[Data('end')]
        #[Length(max: 32, skipOnEmpty: new WhenEmpty())]
        public ?string $end = null,
        #[Data('include_ids')]
        public array|string|null $includeIds = null,
    ) {
    }

    public function resolvedFilterId(): ?int
    {
        if (is_numeric($this->filterId) && (int) $this->filterId > 0) {
            return (int) $this->filterId;
        }

        return null;
    }

    public function resolvedSearch(): string
    {
        $trimmed = trim((string) ($this->q ?? ''));

        return mb_substr($trimmed, 0, 120);
    }

    public function resolvedPage(): int
    {
        $val = is_numeric($this->page) ? (int) $this->page : 1;

        return max(1, min(10_000, $val));
    }

    public function resolvedLimit(): int
    {
        $val = is_numeric($this->limit) ? (int) $this->limit : self::DEFAULT_LIMIT;

        return max(self::MIN_LIMIT, min(self::MAX_LIMIT, $val));
    }

    public function resolvedOffset(): int
    {
        return ($this->resolvedPage() - 1) * $this->resolvedLimit();
    }

    public function resolvedStart(): ?string
    {
        return self::normalizeDateBound($this->start);
    }

    public function resolvedEnd(): ?string
    {
        return self::normalizeDateBound($this->end);
    }

    /** @return list<int> */
    public function resolvedIncludeIds(): array
    {
        $rawList = [];
        if (is_array($this->includeIds)) {
            $rawList = $this->includeIds;
        } elseif (is_string($this->includeIds) && trim($this->includeIds) !== '') {
            $rawList = explode(',', $this->includeIds);
        }

        $ids = [];
        foreach ($rawList as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $str = trim((string) $item);
            if (preg_match('/^[1-9]\d{0,9}$/', $str) === 1) {
                $ids[] = (int) $str;
            }
            if (count($ids) >= self::MAX_INCLUDE_IDS) {
                break;
            }
        }

        return array_values(array_unique($ids));
    }

    private static function normalizeDateBound(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $clean = str_replace('T', ' ', trim($raw));
        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:\s+\d{2}:\d{2}(?::\d{2})?)?$/', $clean) !== 1) {
            return null;
        }

        return $clean;
    }
}
