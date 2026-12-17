<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use Psr\Http\Message\ServerRequestInterface;

/**
 * DataGrid Request State DTO.
 *
 * Extracts and sanitizes HTTP query parameters for pagination, sorting, and column filtering.
 *
 * @package App\Core\Grid
 */
final readonly class GridRequest
{
    public const int DEFAULT_LIMIT = 25;
    public const int MAX_DEFAULT_LIMIT = 50;
    public const int MAX_PAGE = 10000;
    public const int MAX_OFFSET = 100000;

    /**
     * GridRequest constructor.
     *
     * @param int                   $page                 Current 1-indexed page number.
     * @param int                   $limit                Number of items per page.
     * @param string|null           $sortColumn           Active sort column key.
     * @param string                $sortDirection        Sort direction ('ASC' or 'DESC').
     * @param array<string, string> $filters              Column key -> search filter string mapping.
     * @param bool                  $hasExplicitSort      Whether sort column was explicitly passed in request.
     * @param bool                  $hasExplicitDirection Whether sort direction was explicitly passed in request.
     * @param int|null              $recordStatus         Record status code (0..3, null=All).
     * @param int|null              $specialAccess        Special access level (0..3, null=All).
     * @param string|null           $level                System operational level (admin, user, etc.).
     * @param string|null           $search               Optional cross-column search query (`?search=` / `?q=`).
     * @param bool                  $reuseFacets          Client already holds total and status counts for this
     *                                                    filter set (`?facets=0`, sent on paging and sorting).
     */
    public function __construct(
        public int $page = 1,
        public int $limit = 15,
        public ?string $sortColumn = null,
        public string $sortDirection = 'ASC',
        public array $filters = [],
        public bool $hasExplicitSort = false,
        public bool $hasExplicitDirection = false,
        public ?int $recordStatus = null,
        public ?int $specialAccess = null,
        public ?string $level = null,
        public ?string $search = null,
        public bool $reuseFacets = false,
    ) {
    }

    /**
     * Factory method creating GridRequest from PSR-7 ServerRequestInterface instance.
     *
     * @param ServerRequestInterface $request     PSR-7 Server request instance.
     * @param string                 $defaultSort Fallback sort column key.
     * @return self Populated GridRequest value object.
     */
    public static function fromRequest(ServerRequestInterface $request, string $defaultSort = 'id'): self
    {
        /** @var array<string, mixed> $queryParams */
        $queryParams = $request->getQueryParams();

        [$page, $limit] = self::resolvePaginationBounds($queryParams);

        $rawSort = isset($queryParams['sort']) && is_string($queryParams['sort'])
            ? trim($queryParams['sort'])
            : '';
        $cleanSort = GlobalInputSanitizer::sanitizeIdentifier($rawSort);
        $hasExplicitSort = $cleanSort !== '';
        $sortColumn = $hasExplicitSort ? $cleanSort : $defaultSort;

        $rawDir = $queryParams['dir'] ?? ($queryParams['order'] ?? null);
        $hasExplicitDirection = $rawDir !== null && is_string($rawDir) && trim($rawDir) !== '';
        $dirCandidate = strtoupper(trim((string) ($rawDir ?? 'ASC')));
        $sortDirection = in_array($dirCandidate, ['ASC', 'DESC'], true) ? $dirCandidate : 'ASC';

        $specialAccess = self::parseSpecialAccess($queryParams);
        $level = self::extractLevelFromRequest($request);

        $filters = self::parseFilters($queryParams);
        $search = self::parseSearchQuery($queryParams, $filters);
        unset($filters['_search']);

        return new self(
            $page,
            $limit,
            $sortColumn,
            $sortDirection,
            $filters,
            $hasExplicitSort,
            $hasExplicitDirection,
            $specialAccess,
            $specialAccess,
            $level,
            $search,
            ($queryParams['facets'] ?? null) === '0'
        );
    }

    /**
     * Resolves optional target operational tier from `X-Target-Level` / `X-Target-Tier` header or query fallback.
     */
    public static function extractLevelFromRequest(?ServerRequestInterface $request): ?string
    {
        if ($request === null) {
            return null;
        }
        $headerLevel = trim($request->getHeaderLine('X-Target-Level'))
            ?: trim($request->getHeaderLine('X-Target-Tier'))
            ?: trim($request->getHeaderLine('X-Admin-Tier'));
        if ($headerLevel === '' && $request->getAttribute('internal_subrequest') === true) {
            $headerLevel = trim($request->getHeaderLine('X-App-Tier'));
        }
        $queryParams = $request->getQueryParams();
        $queryCandidate = $queryParams['level'] ?? ($queryParams['tier'] ?? null);
        $rawCandidate = $headerLevel;
        if ($rawCandidate === '' && is_string($queryCandidate)) {
            $rawCandidate = trim($queryCandidate);
        }
        $clean = $rawCandidate !== '' ? GlobalInputSanitizer::sanitizeIdentifier($rawCandidate) : '';

        return $clean !== '' ? strtolower($clean) : null;
    }

    /**
     * @param array<string, mixed>  $queryParams
     * @param array<string, string> $filters
     */
    private static function parseSearchQuery(array $queryParams, array $filters): ?string
    {
        $raw = $queryParams['search'] ?? ($queryParams['q'] ?? ($filters['_search'] ?? null));
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $clean = trim(GlobalInputSanitizer::sanitizeString(mb_substr(trim((string) $raw), 0, 200)));

        return $clean !== '' ? $clean : null;
    }

    /**
     * Resolves bounded pagination page and per-page limit from query parameters.
     *
     * @param array<string, mixed> $queryParams
     * @return array{0: int, 1: int}
     */
    private static function resolvePaginationBounds(array $queryParams): array
    {
        $maxCeiling = max(1, RuntimeSettingResolver::getBootstrapInt('datagrid_max_limit', 500));
        $defaultCap = min($maxCeiling, self::MAX_DEFAULT_LIMIT);
        $resolvedDefault = RuntimeSettingResolver::getInt('datagrid_default_limit', null, null, $defaultCap);
        $defaultLimit = $resolvedDefault > 1 ? $resolvedDefault : min(self::DEFAULT_LIMIT, $defaultCap);
        $allowedLimits = array_values(array_filter(
            RuntimeSettingResolver::getIntList('datagrid_allowed_limits'),
            static fn(int $val): bool => $val >= 1 && $val <= $maxCeiling
        ));
        if (!in_array($defaultLimit, $allowedLimits, true)) {
            $allowedLimits[] = $defaultLimit;
        }
        $maxAllowed = max($allowedLimits);
        $rawPerPage = isset($queryParams['per_page']) && $queryParams['per_page'] !== ''
            ? $queryParams['per_page']
            : ($queryParams['limit'] ?? null);
        $hasExplicitLimit = $rawPerPage !== null && is_numeric($rawPerPage);
        $limitCandidate = $hasExplicitLimit ? (int) $rawPerPage : $defaultLimit;
        $limit = ($limitCandidate >= 1 && $limitCandidate <= $maxAllowed) ? $limitCandidate : $defaultLimit;
        $maxPageForLimit = max(1, min(self::MAX_PAGE, intdiv(self::MAX_OFFSET, $limit) + 1));
        $page = max(1, min($maxPageForLimit, (int) ($queryParams['page'] ?? 1)));

        return [$page, $limit];
    }

    /**
     * @param array<string, mixed> $queryParams
     */
    private static function parseSpecialAccess(array $queryParams): ?int
    {
        $rawAccess = $queryParams['special_access'] ?? null;
        if ($rawAccess === null || $rawAccess === '') {
            return null;
        }
        $candidate = (int) $rawAccess;

        return \App\Core\Engine\Domain\Model\SpecialAccess::isValid($candidate) ? $candidate : null;
    }

    /**
     * Returns a copy of this request with a normalized operational tier level.
     */
    public function withLevel(?string $level): self
    {
        return new self(
            $this->page,
            $this->limit,
            $this->sortColumn,
            $this->sortDirection,
            $this->filters,
            $this->hasExplicitSort,
            $this->hasExplicitDirection,
            $this->recordStatus,
            $this->specialAccess,
            $level,
            $this->search,
            $this->reuseFacets
        );
    }

    /**
     * Returns a copy of this request with an additional or overridden column filter.
     */
    public function withFilter(string $key, string $value): self
    {
        $filters = $this->filters;
        $filters[$key] = $value;

        return new self(
            $this->page,
            $this->limit,
            $this->sortColumn,
            $this->sortDirection,
            $filters,
            $this->hasExplicitSort,
            $this->hasExplicitDirection,
            $this->recordStatus,
            $this->specialAccess,
            $this->level,
            $this->search,
            $this->reuseFacets
        );
    }

    /**
     * Extracts and normalizes column filter parameters from query parameters array.
     *
     * @param array<string, mixed> $queryParams Query parameters map.
     * @return array<string, string> Normalized filter map.
     */
    private static function parseFilters(array $queryParams): array
    {
        /** @var array<string, string> $filters */
        $filters = [];

        if (isset($queryParams['filter']) && is_array($queryParams['filter'])) {
            self::appendFilterArray($filters, $queryParams['filter']);
        }

        if (isset($queryParams['filters'])) {
            $rawFilters = is_string($queryParams['filters'])
                ? json_decode($queryParams['filters'], true)
                : $queryParams['filters'];
            self::appendFilterArray($filters, $rawFilters);
        }

        self::appendPrefixedFilters($filters, $queryParams);

        return $filters;
    }

    /**
     * Appends key-value filter pairs from raw map.
     *
     * @param array<string, string> $filters Accumulated filters map.
     * @param mixed                 $raw     Raw array or dictionary.
     */
    private static function appendFilterArray(array &$filters, mixed $raw): void
    {
        if (!is_array($raw)) {
            return;
        }
        foreach ($raw as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value))) {
                $cleanKey = GlobalInputSanitizer::sanitizeIdentifier($key);
                $cleanVal = GlobalInputSanitizer::sanitizeString((string) $value);
                if ($cleanKey !== '' && $cleanVal !== '') {
                    $filters[$cleanKey] = $cleanVal;
                }
            }
        }
    }

    /**
     * Appends filter_* prefixed query parameters (excluding reserved filter_id).
     *
     * @param array<string, string> $filters     Accumulated filters map.
     * @param array<string, mixed>  $queryParams Query parameters map.
     */
    private static function appendPrefixedFilters(array &$filters, array $queryParams): void
    {
        foreach ($queryParams as $k => $v) {
            if ($k === 'filter_id') {
                continue;
            }

            if (str_starts_with($k, 'filter_') && (is_string($v) || is_numeric($v))) {
                $cleanKey = GlobalInputSanitizer::sanitizeIdentifier(substr($k, 7));
                $cleanVal = GlobalInputSanitizer::sanitizeString((string) $v);
                if ($cleanKey !== '' && $cleanVal !== '') {
                    $filters[$cleanKey] = $cleanVal;
                }
            }
        }
    }
}
