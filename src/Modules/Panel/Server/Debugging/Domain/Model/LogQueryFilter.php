<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Filter, correlation, and pagination parameter criteria for querying tier log entries.
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Model
 */
final readonly class LogQueryFilter
{
    public const int DEFAULT_LIMIT = 25;
    public const int MAX_LIMIT = 1000;
    public const string DEFAULT_FILENAME = 'php_errors.log';
    public const string ALL_FILES = 'all';

    public int $limit;

    /**
     * LogQueryFilter constructor.
     *
     * @param string $filename Target log filename or 'all' (defaults to php_errors.log).
     * @param string|null $errorId Specific Error ID to locate immediately.
     * @param string|null $search Free-text query substring.
     * @param string|null $level Optional error level/category filter.
     * @param int $limit Maximum number of entries to return (capped at MAX_LIMIT).
     * @param int $offset Pagination offset.
     * @param string|null $session Optional session hash correlation filter.
     * @param string|null $ip Optional client IP correlation filter.
     * @param string|null $user Optional user identifier correlation filter.
     */
    public function __construct(
        public string $filename = self::DEFAULT_FILENAME,
        public ?string $errorId = null,
        public ?string $search = null,
        public ?string $level = null,
        int $limit = self::DEFAULT_LIMIT,
        public int $offset = 0,
        public ?string $session = null,
        public ?string $ip = null,
        public ?string $user = null
    ) {
        $this->limit = min(max(1, $limit), self::MAX_LIMIT);
    }

    /**
     * Checks if this query is an exact Error ID lookup.
     *
     * @return bool True if looking up a specific Error ID.
     */
    public function isErrorIdLookup(): bool
    {
        return $this->errorId !== null && trim($this->errorId) !== '';
    }

    /**
     * Creates an instance from raw request query parameters.
     *
     * @param array<string, mixed> $params Query parameters map.
     * @return self Filter instance.
     */
    public static function fromArray(array $params): self
    {
        $filename = self::nonEmptyParam($params, 'file') ?? self::DEFAULT_FILENAME;
        $limit = self::numericIntParam($params, 'limit', self::DEFAULT_LIMIT);
        $offset = max(0, self::numericIntParam($params, 'offset', 0));

        return new self(
            filename: $filename,
            errorId: self::nonEmptyParam($params, 'error_id'),
            search: self::nonEmptyParam($params, 'search'),
            level: self::resolveLogLevel($params),
            limit: $limit,
            offset: $offset,
            session: self::nonEmptyParam($params, 'session'),
            ip: self::nonEmptyParam($params, 'ip'),
            user: self::nonEmptyParam($params, 'user')
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function nonEmptyParam(array $params, string $key): ?string
    {
        if (!isset($params[$key])) {
            return null;
        }
        $trimmed = trim((string) $params[$key]);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function resolveLogLevel(array $params): ?string
    {
        $level = self::nonEmptyParam($params, 'log_level') ?? self::nonEmptyParam($params, 'level');
        if ($level === null) {
            return null;
        }
        $ids = [1, ...array_values(TierRegistry::workloadPrefixIdMap())];
        $tierAliases = [
            ...TierRegistry::names(),
            'admin',
            'tenant',
            'user',
            ...array_map('strval', $ids),
        ];

        return in_array(strtolower($level), $tierAliases, true) ? null : $level;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function numericIntParam(array $params, string $key, int $default): int
    {
        return isset($params[$key]) && is_numeric($params[$key]) ? (int) $params[$key] : $default;
    }
}
