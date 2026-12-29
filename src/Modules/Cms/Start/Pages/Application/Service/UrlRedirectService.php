<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Modules\Cms\Start\Pages\Infrastructure\Repository\SqlUrlRedirectRepository;
use PDO;

/**
 * Storefront URL Redirect & 404 Collector Service.
 *
 * Automatically records 301 redirects when article/category/menu slugs change,
 * collapses redirect chains (A -> B -> C becomes A -> C), enforces strict internal
 * path validation via SafeRedirectPathNormalizer to prevent open redirects,
 * and logs 404 misses with anti-scanner probe filtering and capacity protection.
 *
 * @package App\Modules\Cms\Start\Pages\Application\Service
 */
final readonly class UrlRedirectService
{
    /** @var list<string> Disallowed substrings in 404 paths (scanner & exploit probes). */
    private const array BLOCKED_PROBE_FRAGMENTS = [
        '..', '<', '>', "'", '"', ';', 'mosconfig_', '=http',
        '/wp-admin', '/wp-login', '/wp-content', '/wp-includes', 'xmlrpc.php', 'wlwmanifest.xml',
        '/phpmyadmin', '/pma', '/.env', '/.git', '/vendor/', '/cgi-bin', '/actuator', '/autodiscover',
    ];

    /** @var list<string> Disallowed file extensions for 404 collection. */
    private const array BLOCKED_PROBE_EXTENSIONS = [
        '.php', '.env', '.git', '.sql', '.bak', '.tar', '.zip', '.gz',
        '.ini', '.log', '.sh', '.asp', '.aspx', '.jsp', '.cgi', '.map', '.ico',
    ];

    private SqlUrlRedirectRepository $repository;

    public function __construct(
        PDO|SqlUrlRedirectRepository $pdoOrRepository,
        ?string $tablePrefix = null,
        private bool $collectNotFoundHits = true,
        private int $maxUnassigned404Records = 1000
    ) {
        $this->repository = $pdoOrRepository instanceof SqlUrlRedirectRepository
            ? $pdoOrRepository
            : new SqlUrlRedirectRepository($pdoOrRepository, $tablePrefix);
    }

    /**
     * Registers or updates a 301/302 redirect rule and collapses redirect chains.
     * Rejects external URLs, protocol-relative paths, backslash bypasses, and control characters.
     */
    public function registerSlugRedirect(
        string $oldUrl,
        string $newUrl,
        int $statusCode = 301,
        string $comment = ''
    ): void {
        $normalizedOld = $this->normalizeSafeInternalPath($oldUrl, true);
        $normalizedNew = $this->normalizeSafeInternalPath($newUrl, false);

        if ($normalizedOld === '' || $normalizedNew === '' || $normalizedOld === $normalizedNew) {
            return;
        }

        $safeCode = in_array($statusCode, [301, 302, 307, 308], true) ? $statusCode : 301;
        $safeComment = $comment !== '' ? substr($comment, 0, 255) : null;

        $this->repository->upsertSlugRedirect($normalizedOld, $normalizedNew, $safeCode, $safeComment);
    }

    /**
     * Resolves an active redirect target for the requested path and increments its hit counter.
     * Returns null if the stored target fails SafeRedirectPathNormalizer::isSafe().
     *
     * @return array{new_url: string, status_code: int}|null
     */
    public function resolveRedirect(string $requestedPath, bool $preserveQueryString = false): ?array
    {
        $normalized = $this->normalizeLookupPath($requestedPath);
        $row = $normalized !== '' ? $this->repository->findActiveRedirectByOldUrl($normalized) : null;
        if ($row === null) {
            return null;
        }

        $storedTarget = trim((string) ($row['new_url'] ?? ''));
        if ($storedTarget === '' || !SafeRedirectPathNormalizer::isSafe($storedTarget)) {
            return null;
        }

        $this->repository->incrementHitById((int) $row['id']);

        $targetUrl = $storedTarget;
        if ($preserveQueryString) {
            $safeQuery = $this->extractSafeQueryString($requestedPath);
            if ($safeQuery !== '') {
                $separator = str_contains($targetUrl, '?') ? '&' : '?';
                $candidateWithQuery = $targetUrl . $separator . $safeQuery;
                if (SafeRedirectPathNormalizer::isSafe($candidateWithQuery)) {
                    $targetUrl = $candidateWithQuery;
                }
            }
        }

        return [
            'new_url'     => $targetUrl,
            'status_code' => (int) ($row['status_code'] ?? 301),
        ];
    }

    /**
     * Records a 404 Not Found hit so administrators can map broken incoming links.
     * Filters out automated vulnerability scanner probes and enforces table capacity limits.
     */
    public function recordNotFoundHit(string $requestedPath): void
    {
        if (!$this->collectNotFoundHits) {
            return;
        }

        $normalized = $this->normalizeLookupPath($requestedPath);
        if ($normalized === '' || $this->isScannerProbePath($normalized)) {
            return;
        }

        if ($this->isNotFoundCapacityReached()) {
            $this->repository->incrementHitByOldUrl($normalized);
            return;
        }

        $this->repository->upsertNotFoundHit($normalized);
    }

    /**
     * Checks whether a normalized path matches known vulnerability scanner or bot probe patterns.
     */
    public function isScannerProbePath(string $normalizedPath): bool
    {
        $lower = strtolower($normalizedPath);

        foreach (self::BLOCKED_PROBE_FRAGMENTS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return array_any(
            self::BLOCKED_PROBE_EXTENSIONS,
            static fn(string $ext): bool => str_ends_with($lower, $ext)
        );
    }

    private function isNotFoundCapacityReached(): bool
    {
        if ($this->maxUnassigned404Records <= 0) {
            return false;
        }

        return $this->repository->countUnassignedNotFoundRecords() >= $this->maxUnassigned404Records;
    }

    private function extractSafeQueryString(string $rawUrl): string
    {
        $query = \App\Shared\Http\SafeUriParser::extractQuery($rawUrl);
        if ($query === null || trim($query) === '') {
            return '';
        }

        $cleaned = preg_replace('/[^a-zA-Z0-9_=&.%+-]/', '', trim($query)) ?? '';
        return substr($cleaned, 0, 255);
    }

    /**
     * Validates and normalizes a redirect path without stripping external hosts.
     */
    private function normalizeSafeInternalPath(string $rawPath, bool $allowRelativeWithoutSlash): string
    {
        $trimmed = trim($rawPath);
        if (
            $trimmed === ''
            || preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1
            || preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*:#', $trimmed) === 1
            || str_starts_with($trimmed, '//')
            || str_contains($trimmed, '\\')
        ) {
            return '';
        }

        $candidate = $allowRelativeWithoutSlash && !str_starts_with($trimmed, '/')
            ? '/' . $trimmed
            : $trimmed;

        if (!SafeRedirectPathNormalizer::isSafe($candidate)) {
            return '';
        }

        $cleanPath = \App\Shared\Http\SafeUriParser::extractPath($candidate, $candidate);
        if ($cleanPath !== '/') {
            $cleanPath = rtrim($cleanPath, '/');
        }

        $normalized = substr($cleanPath, 0, 255);

        return SafeRedirectPathNormalizer::isSafe($normalized) ? $normalized : '';
    }

    private function normalizeLookupPath(string $path): string
    {
        $trimmed = trim($path);
        if (
            $trimmed === ''
            || preg_match('/[\x00-\x1f\x7f]/', $trimmed) === 1
            || preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*:#', $trimmed) === 1
            || str_starts_with($trimmed, '//')
            || str_contains($trimmed, '\\')
        ) {
            return '';
        }

        $clean = trim(\App\Shared\Http\SafeUriParser::extractPath($trimmed, $trimmed));
        if ($clean === '') {
            return '';
        }

        $withLeadingSlash = '/' . ltrim($clean, '/');
        if ($withLeadingSlash !== '/') {
            $withLeadingSlash = rtrim($withLeadingSlash, '/');
        }

        $normalized = substr($withLeadingSlash, 0, 255);

        return SafeRedirectPathNormalizer::isSafe($normalized) ? $normalized : '';
    }
}
