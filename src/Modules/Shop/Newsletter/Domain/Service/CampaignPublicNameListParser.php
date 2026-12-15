<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Newsletter\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Parses comma `,` and semicolon `;` separated public campaign name lists for `NewsletterPluginBlock`
 * and Shop newsletter DTOs / allowlists.
 */
final class CampaignPublicNameListParser
{
    public const int MAX_CAMPAIGN_NAME_LENGTH = 191;
    private const string SPLIT_PATTERN = '/[,;]+/u';

    /**
     * Splits strings by `,` or `;` (or flattens arrays), normalizes whitespace, filters control characters
     * and overlong values (`> 191` chars), and deduplicates case-insensitively while preserving display case.
     *
     * @return list<string>
     */
    public static function parse(mixed $raw): array
    {
        $seenLower = [];
        $result = [];
        foreach (self::extractRawCandidates($raw) as $candidate) {
            $clean = self::sanitizeSingleCandidate($candidate);
            if ($clean === null) {
                continue;
            }
            $lower = mb_strtolower($clean, 'UTF-8');
            if (!isset($seenLower[$lower])) {
                $seenLower[$lower] = true;
                $result[] = $clean;
            }
        }

        return $result;
    }

    /** @return list<mixed> */
    private static function extractRawCandidates(mixed $raw): array
    {
        if (is_string($raw)) {
            return self::splitStringCandidates($raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $candidates = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                array_push($candidates, ...(preg_split(self::SPLIT_PATTERN, $item) ?: []));
            } elseif (is_scalar($item)) {
                $candidates[] = (string) $item;
            }
        }

        return $candidates;
    }

    /** @return list<mixed> */
    private static function splitStringCandidates(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed !== '' && str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return array_values($decoded);
            }
        }

        return preg_split(self::SPLIT_PATTERN, $trimmed) ?: [];
    }

    private static function sanitizeSingleCandidate(mixed $candidate): ?string
    {
        if (!is_scalar($candidate)) {
            return null;
        }
        $rawCandidate = (string) $candidate;
        if (preg_match('/[\x00-\x1F\x7F<>]/u', $rawCandidate) === 1) {
            return null;
        }
        $clean = preg_replace('/\s+/u', ' ', trim($rawCandidate)) ?? '';

        return ($clean !== '' && mb_strlen($clean, 'UTF-8') <= self::MAX_CAMPAIGN_NAME_LENGTH) ? $clean : null;
    }

    /**
     * Matches requested campaign names against a server-side allowlist (case-insensitively), returning
     * canonical display names from `$allowedNames`.
     *
     * @param list<string> $requestedNames
     * @param list<string> $allowedNames
     * @return list<string>
     */
    public static function intersectAllowed(array $requestedNames, array $allowedNames): array
    {
        $canonicalByLower = [];
        foreach ($allowedNames as $allowed) {
            $canonicalByLower[mb_strtolower(trim($allowed), 'UTF-8')] = trim($allowed);
        }

        $matched = [];
        foreach (self::parse($requestedNames) as $req) {
            $lower = mb_strtolower($req, 'UTF-8');
            if (isset($canonicalByLower[$lower]) && !in_array($canonicalByLower[$lower], $matched, true)) {
                $matched[] = $canonicalByLower[$lower];
            }
        }

        return $matched;
    }

    /**
     * Excludes `$excludedNames` from `$candidates` case-insensitively while preserving candidate display case.
     *
     * @param list<string> $candidates
     * @param list<string> $excludedNames
     * @return list<string>
     */
    public static function exclude(array $candidates, array $excludedNames): array
    {
        $excludedLower = [];
        foreach ($excludedNames as $item) {
            $excludedLower[mb_strtolower(trim($item), 'UTF-8')] = true;
        }

        $remaining = [];
        foreach ($candidates as $cand) {
            if (!isset($excludedLower[mb_strtolower(trim($cand), 'UTF-8')])) {
                $remaining[] = $cand;
            }
        }

        return $remaining;
    }
}
