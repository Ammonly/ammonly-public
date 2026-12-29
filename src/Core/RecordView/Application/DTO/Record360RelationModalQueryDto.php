<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordView\Application\Service\RecordViewPreferenceSanitizer;

/**
 * Validated, sanitized query parameters DTO for the 360° Relation List Modal DataGrid
 * (`GET /htmx/record-360/{module}/{id}/relations/{targetModule}/modal`).
 */
final readonly class Record360RelationModalQueryDto
{
    public const array ALLOWED_PER_PAGE = [10, 25, 50, 100];
    public const int DEFAULT_PER_PAGE = 25;

    public function __construct(
        public int $page = 1,
        public int $perPage = self::DEFAULT_PER_PAGE,
        public string $search = '',
        public string $sortBy = '',
        public string $sortDir = 'desc',
        public int $filterId = 0,
        public string $status = '',
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQueryParams(array $query): self
    {
        $page = max(1, min(500, self::scalarInt($query, 'page', 1)));
        $rawPerPage = self::scalarInt($query, 'per_page', self::DEFAULT_PER_PAGE);
        $perPage = in_array($rawPerPage, self::ALLOWED_PER_PAGE, true) ? $rawPerPage : self::DEFAULT_PER_PAGE;
        $search = mb_substr(self::scalarString($query, 'q'), 0, 120, 'UTF-8');

        $rawSort = strtolower(self::scalarString($query, 'sort'));
        $isValidSort = $rawSort === 'primary'
            || preg_match(RecordViewPreferenceSanitizer::IDENT_PATTERN, $rawSort) === 1;
        $sortBy = $isValidSort ? $rawSort : '';

        $rawDir = strtolower(self::scalarString($query, 'dir'));
        $defaultDir = $sortBy !== '' ? 'asc' : 'desc';
        $sortDir = in_array($rawDir, ['asc', 'desc'], true) ? $rawDir : $defaultDir;

        $filterId = max(0, self::scalarInt($query, 'filter_id', 0));
        $rawStatus = self::scalarString($query, 'status');
        $status = preg_match('/^[\p{L}\p{N}_\- ]{1,64}$/u', $rawStatus) === 1 ? $rawStatus : '';

        return new self($page, $perPage, $search, $sortBy, $sortDir, $filterId, $status);
    }

    /** @param array<string, mixed> $query */
    private static function scalarString(array $query, string $key): string
    {
        $val = $query[$key] ?? null;

        return is_scalar($val) ? trim((string) $val) : '';
    }

    /** @param array<string, mixed> $query */
    private static function scalarInt(array $query, string $key, int $default): int
    {
        $val = $query[$key] ?? null;

        return is_scalar($val) && is_numeric($val) ? (int) $val : $default;
    }
}
