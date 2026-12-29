<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\Contract\TierStoragePathResolverInterface;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Domain\Model\LogEntryDto;
use App\Modules\Panel\Server\Debugging\Domain\Model\LogQueryFilter;
use App\Modules\Panel\Server\Debugging\Domain\Service\Contract\TierLogReaderServiceInterface;
use InvalidArgumentException;

/**
 * Enterprise Service for reading, filtering, correlating, and maintaining tier-isolated log files.
 *
 * Implements strict Anti-Path-Traversal sandboxing, restricting all file operations
 * exclusively to whitelisted filenames inside the resolved tier logs directory.
 *
 * @package App\Modules\Panel\Server\Debugging\Application\Service
 */
final class TierLogReaderService implements TierLogReaderServiceInterface
{
    private const int MAX_RAW_ITEMS_SCAN = 10000;
    private const array ALLOWED_LOG_FILES = [
        'php_errors.log',
        'client_errors.log',
        'js_errors.log',
        'queries.log',
        'installer.log',
    ];
    private const array LINE_ORIENTED_FILES = ['queries.log', 'installer.log'];

    private readonly TierStoragePathResolverInterface $pathResolver;
    private readonly ReverseLogFileReader $reverseReader;
    private readonly LogEntryParser $parser;
    private readonly string $basePath;

    /** @var array<string, list<LogEntryDto>> Per-instance single-pass memoization cache */
    private array $queryCache = [];

    /**
     * TierLogReaderService constructor.
     */
    public function __construct(
        ?string $basePath = null,
        ?TierStoragePathResolverInterface $pathResolver = null,
        ?ReverseLogFileReader $reverseReader = null,
        ?LogEntryParser $parser = null
    ) {
        $this->basePath = $basePath !== null
            ? rtrim(str_replace('\\', '/', $basePath), '/')
            : dirname(__DIR__, 7);
        $this->pathResolver = $pathResolver ?? new TierStoragePathResolver();
        $this->reverseReader = $reverseReader ?? new ReverseLogFileReader();
        $this->parser = $parser ?? new LogEntryParser();
    }

    /**
     * Single-pass query returning both paginated entries and total matching deduplicated count.
     *
     * @return array{entries: list<LogEntryDto>, total: int}
     */
    public function queryLogPage(AppTier $tier, LogQueryFilter $filter): array
    {
        $deduplicated = $this->resolveDeduplicatedEntries($tier, $filter);

        return [
            'entries' => array_slice($deduplicated, $filter->offset, $filter->limit),
            'total' => count($deduplicated),
        ];
    }

    /** {@inheritdoc} */
    public function getLogEntries(AppTier $tier, LogQueryFilter $filter): array
    {
        return array_slice($this->resolveDeduplicatedEntries($tier, $filter), $filter->offset, $filter->limit);
    }

    /** {@inheritdoc} */
    public function countLogEntries(AppTier $tier, LogQueryFilter $filter): int
    {
        return count($this->resolveDeduplicatedEntries($tier, $filter));
    }

    /**
     * @return list<LogEntryDto>
     */
    private function resolveDeduplicatedEntries(AppTier $tier, LogQueryFilter $filter): array
    {
        $cacheKey = $this->buildQueryCacheKey($tier, $filter);
        if (isset($this->queryCache[$cacheKey])) {
            return $this->queryCache[$cacheKey];
        }

        if (strtolower(trim($filter->filename)) === LogQueryFilter::ALL_FILES) {
            $deduplicated = $this->getUnifiedLogEntries($tier, $filter);
        } else {
            $parsed = $this->readAndFilterSingleFile($tier, $filter->filename, $filter);
            $deduplicated = $this->parser->collapseConsecutiveDuplicates($parsed);
        }

        if (count($this->queryCache) >= 16) {
            array_shift($this->queryCache);
        }
        $this->queryCache[$cacheKey] = $deduplicated;

        return $deduplicated;
    }

    /**
     * {@inheritdoc}
     */
    public function findEntryByErrorId(AppTier $tier, string $errorId, ?string $filename = null): ?LogEntryDto
    {
        $targetFile = $filename ?? LogQueryFilter::DEFAULT_FILENAME;
        $filter = new LogQueryFilter(filename: $targetFile, errorId: $errorId, limit: 1);
        $entries = $this->getLogEntries($tier, $filter);

        return $entries[0] ?? null;
    }

    /** {@inheritdoc} */
    public function clearLogFile(AppTier $tier, string $filename): bool
    {
        $filePath = $this->resolveCanonicalTierFilePath($tier, $filename);
        if ($filePath === null || !is_file($filePath) || is_link($filePath)) {
            return false;
        }

        $handle = is_writable($filePath) ? fopen($filePath, 'r+b') : false;
        if ($handle === false) {
            return false;
        }

        try {
            flock($handle, LOCK_EX);
            ftruncate($handle, 0);
            flock($handle, LOCK_UN);
            $this->queryCache = [];
            return true;
        } finally {
            fclose($handle);
        }
    }

    /** {@inheritdoc} */
    public function getLogFilePath(AppTier $tier, string $filename): string
    {
        return $this->resolveExistingFilePath($tier, $filename);
    }

    /** {@inheritdoc} */
    public function getAllowedLogFilenames(): array
    {
        return self::ALLOWED_LOG_FILES;
    }

    /** @return list<LogEntryDto> */
    private function getUnifiedLogEntries(AppTier $tier, LogQueryFilter $filter): array
    {
        $merged = [];
        foreach (self::ALLOWED_LOG_FILES as $filename) {
            array_push($merged, ...$this->readAndFilterSingleFile($tier, $filename, $filter));
        }

        usort(
            $merged,
            static fn(LogEntryDto $a, LogEntryDto $b): int => strcmp($b->timestamp, $a->timestamp)
        );

        return $this->parser->collapseConsecutiveDuplicates($merged);
    }

    /**
     * @return list<LogEntryDto>
     */
    private function readAndFilterSingleFile(AppTier $tier, string $filename, LogQueryFilter $filter): array
    {
        $filePath = $this->resolveExistingFilePath($tier, $filename);
        if (!is_file($filePath) || is_link($filePath)) {
            return [];
        }

        $rawItems = $this->readRawItemsFromFile($filePath, $filename, self::MAX_RAW_ITEMS_SCAN);

        $parsed = [];
        foreach ($rawItems as $raw) {
            if (trim($raw) === '') {
                continue;
            }
            $entry = $this->parser->parse($raw, $filename);
            if ($this->matchesFilter($entry, $filter)) {
                $parsed[] = $entry;
            }
        }

        return $parsed;
    }

    /**
     * @return array<int, string>
     */
    private function readRawItemsFromFile(string $filePath, string $filename, int $scanCount): array
    {
        if (in_array($filename, self::LINE_ORIENTED_FILES, true)) {
            return $this->reverseReader->readLastLines($filePath, $scanCount);
        }

        $entries = $this->reverseReader->readLastEntries($filePath, $scanCount);
        if (count($entries) === 1 && substr_count($entries[0], "\n") > 30 && !str_contains($entries[0], 'Message:')) {
            return $this->reverseReader->readLastLines($filePath, $scanCount);
        }

        return $entries;
    }

    /**
     * Resolves safe tier log file path with read-only fallback to root storage/logs when tier file is missing/empty.
     *
     * @throws InvalidArgumentException When filename is not in whitelist or attempts traversal.
     */
    private function resolveExistingFilePath(AppTier $tier, string $filename): string
    {
        $filePath = $this->resolveSafeFilePath($tier, $filename);
        if (is_link($filePath)) {
            throw new InvalidArgumentException(sprintf('Access to symlinked log file "%s" is forbidden.', $filename));
        }

        if (!is_file($filePath) || (int) filesize($filePath) === 0) {
            $cleanName = basename(trim($filename));
            $rootFallback = $this->basePath . '/storage/logs/' . $cleanName;
            if (
                !is_link($rootFallback)
                && is_file($rootFallback)
                && ((int) filesize($rootFallback) > 0 || !is_file($filePath))
            ) {
                return $rootFallback;
            }
        }

        return $filePath;
    }

    /**
     * Resolves ONLY the canonical tier log file inside {basePath}/storage/logs/{tier} for write/truncation,
     * never cascading to root storage/logs or system error_log and rejecting symlinks/outside paths.
     *
     * @throws InvalidArgumentException When filename is not in whitelist or attempts traversal.
     */
    private function resolveCanonicalTierFilePath(AppTier $tier, string $filename): ?string
    {
        $filePath = $this->resolveSafeFilePath($tier, $filename);
        $sandboxRoot = $this->basePath . '/storage/logs';
        $tierDir = dirname($filePath);

        if (!str_starts_with($tierDir, $sandboxRoot . '/') || is_link($tierDir) || is_link($filePath)) {
            return null;
        }

        $realSandbox = is_dir($sandboxRoot) ? realpath($sandboxRoot) : false;
        $realFile = is_file($filePath) ? realpath($filePath) : false;
        if (is_string($realSandbox) && is_string($realFile)) {
            $normSandbox = rtrim(str_replace('\\', '/', $realSandbox), '/');
            $normFile = str_replace('\\', '/', $realFile);
            if (!str_starts_with($normFile, $normSandbox . '/')) {
                return null;
            }
        }

        return $filePath;
    }

    /**
     * Strictly verifies and resolves filesystem path for target tier log file.
     *
     * @throws InvalidArgumentException When filename is not in whitelist or attempts traversal.
     */
    private function resolveSafeFilePath(AppTier $tier, string $filename): string
    {
        $cleanName = basename(trim($filename));
        if ($cleanName !== $filename || !in_array($cleanName, self::ALLOWED_LOG_FILES, true)) {
            throw new InvalidArgumentException(sprintf('Access to log file "%s" is forbidden.', $filename));
        }

        $tierDir = rtrim(str_replace('\\', '/', $this->pathResolver->getLogsPath($this->basePath, $tier)), '/');

        return $tierDir . '/' . $cleanName;
    }

    private function buildQueryCacheKey(AppTier $tier, LogQueryFilter $filter): string
    {
        $files = strtolower(trim($filter->filename)) === LogQueryFilter::ALL_FILES
            ? self::ALLOWED_LOG_FILES
            : [trim($filter->filename)];
        $stats = [];
        foreach ($files as $name) {
            if (in_array($name, self::ALLOWED_LOG_FILES, true)) {
                $path = $this->resolveExistingFilePath($tier, $name);
                $stats[] = is_file($path)
                    ? $path . ':' . (int) filesize($path) . ':' . (int) filemtime($path)
                    : $name . ':0';
            }
        }

        return hash('xxh3', implode('|', [
            $tier->value,
            strtolower(trim($filter->filename)),
            (string) $filter->errorId,
            (string) $filter->search,
            (string) $filter->level,
            (string) $filter->session,
            (string) $filter->ip,
            (string) $filter->user,
            implode(',', $stats),
        ]));
    }

    /**
     * Evaluates whether parsed log entry satisfies query and correlation filter criteria.
     */
    private function matchesFilter(LogEntryDto $entry, LogQueryFilter $filter): bool
    {
        if (!$this->matchesErrorIdAndLevel($entry, $filter) || !$this->matchesCorrelation($entry, $filter)) {
            return false;
        }

        if ($filter->search !== null && $filter->search !== '') {
            $haystack = $entry->message . "\n" . $entry->file . "\n"
                . $entry->trace . "\n" . $entry->requestUri . "\n" . ($entry->contextJson ?? '');
            return stripos($haystack, $filter->search) !== false;
        }

        return true;
    }

    private function matchesErrorIdAndLevel(LogEntryDto $entry, LogQueryFilter $filter): bool
    {
        if ($filter->errorId !== null && $filter->errorId !== '') {
            $idMatch = $entry->errorId !== null && stripos($entry->errorId, $filter->errorId) !== false;
            $msgMatch = stripos($entry->message, $filter->errorId) !== false
                || stripos($entry->id, $filter->errorId) !== false;
            if (!$idMatch && !$msgMatch) {
                return false;
            }
        }

        if ($filter->level !== null && $filter->level !== '') {
            return stripos($entry->type, $filter->level) !== false;
        }

        return true;
    }

    private function matchesCorrelation(LogEntryDto $entry, LogQueryFilter $filter): bool
    {
        $checks = [
            [$filter->session, $entry->session],
            [$filter->ip, $entry->ip],
            [$filter->user, $entry->user],
        ];
        foreach ($checks as [$needle, $value]) {
            if ($needle !== null && $needle !== '' && stripos($value, $needle) === false) {
                return false;
            }
        }

        return true;
    }
}
