<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Transliterator;

/**
 * ICU-backed fuzzy entity/company name tokenizer and typo-similarity evaluator (`#622`).
 *
 * Transliterates diacritics via `ext-intl` (`Any-Latin; Latin-ASCII; Lower()`), strips Polish and
 * international legal-form suffixes/prefixes, emits exact + word-order-invariant + blocking-prefix
 * tokens for `< 2 ms` ESR fingerprint index lookups, and scores candidates via bounded Levenshtein distance.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class FuzzyEntityNameTokenizer
{
    private const string BLOCKING_PREFIX = 'fzy4:';

    /**
     * Multi-word and abbreviated legal-form patterns matched AFTER ASCII lowercase transliteration.
     */
    private const string LEGAL_FORMS_ASCII_REGEX = '/\b(?:'
        . 'spolka\s+z\s+ograniczona\s+odpowiedzialnoscia'
        . '|spolka\s+komandytowo[\s\-]+akcyjna'
        . '|spolka\s+komandytowa'
        . '|spolka\s+akcyjna'
        . '|spolka\s+jawna'
        . '|spolka\s+cywilna'
        . '|przedsiebiorstwo\s+produkcyjno\s+handlowo\s+uslugowe'
        . '|firma\s+handlowo\s+uslugowa'
        . '|gmbh\s*(?:&|und)\s*co\.?\s*kg'
        . '|sp\.?\s*z\s*o\.?\s*o\.?'
        . '|s\.?\s*k\.?\s*a\.?'
        . '|sp\.?\s*k\.?'
        . '|sp\.?\s*j\.?'
        . '|s\.?\s*c\.?'
        . '|s\.?\s*a\.?'
        . '|p\.?\s*p\.?\s*h\.?\s*u\.?'
        . '|f\.?\s*h\.?\s*u\.?'
        . '|p\.?\s*h\.?\s*u\.?'
        . '|s\.?\s*r\.?\s*o\.?'
        . '|s\.?\s*a\.?\s*r\.?\s*l\.?'
        . '|s\.?\s*a\.?\s*s\.?'
        . '|b\.?\s*v\.?'
        . '|n\.?\s*v\.?'
        . '|a\.?\s*g\.?'
        . '|gmbh|ltd\.?|llc|inc\.?|corp\.?|plc'
        . ')\b/u';

    /**
     * Builds normalized exact-core, word-sorted, and blocking-key tokens for fingerprint indexing and lookup.
     *
     * @return list<string>
     */
    public static function tokenize(mixed $raw): array
    {
        $coreWords = is_scalar($raw) ? self::extractCoreWords((string) $raw) : [];
        $primary = implode(' ', $coreWords);
        if (strlen($primary) < 2) {
            return [];
        }

        $tokens = [$primary];
        $compact = implode('', $coreWords);
        if (strlen($compact) >= 2) {
            $tokens[] = $compact;
        }

        if (count($coreWords) >= 2 && count($coreWords) <= 6) {
            $sorted = $coreWords;
            sort($sorted, SORT_STRING);
            $tokens[] = implode(' ', $sorted);
        }

        foreach (self::buildBlockingTokens($compact) as $blk) {
            $tokens[] = $blk;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Evaluates similarity between two entity names (`0..100`), returning `0` when a blocking-prefix
     * collision exceeds the 1–2 character typo threshold.
     *
     * @return array{score: int, reason: string}
     */
    public static function evaluateSimilarity(string $leftRaw, string $rightRaw): array
    {
        $leftWords = self::extractCoreWords($leftRaw);
        $rightWords = self::extractCoreWords($rightRaw);
        if ($leftWords === [] || $rightWords === []) {
            return ['score' => 0, 'reason' => 'none'];
        }

        $exactOrCore = self::matchExactOrNormalizedTokens($leftRaw, $rightRaw, $leftWords, $rightWords);

        return $exactOrCore ?? self::scoreEditDistance(implode('', $leftWords), implode('', $rightWords));
    }

    /**
     * @param list<string> $leftWords
     * @param list<string> $rightWords
     * @return array{score: int, reason: string}|null
     */
    private static function matchExactOrNormalizedTokens(
        string $leftRaw,
        string $rightRaw,
        array $leftWords,
        array $rightWords,
    ): ?array {
        if (mb_strtolower(trim($leftRaw), 'UTF-8') === mb_strtolower(trim($rightRaw), 'UTF-8')) {
            return ['score' => 100, 'reason' => 'exact_match'];
        }

        if (
            implode(' ', $leftWords) === implode(' ', $rightWords)
            || implode('', $leftWords) === implode('', $rightWords)
        ) {
            return ['score' => 98, 'reason' => 'normalized_legal_form'];
        }

        $leftSorted = $leftWords;
        $rightSorted = $rightWords;
        sort($leftSorted, SORT_STRING);
        sort($rightSorted, SORT_STRING);

        return $leftSorted === $rightSorted
            ? ['score' => 95, 'reason' => 'reordered_tokens']
            : null;
    }

    /**
     * Checks whether a token string is an approximate blocking key rather than a canonical exact token.
     */
    public static function isBlockingToken(string $token): bool
    {
        return str_starts_with($token, self::BLOCKING_PREFIX);
    }

    /**
     * @return list<string>
     */
    public static function extractCoreWords(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }

        $ascii = self::transliterateToAsciiLower($trimmed);
        $stripped = (string) preg_replace(self::LEGAL_FORMS_ASCII_REGEX, ' ', $ascii);
        $alnum = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $stripped));
        if ($alnum === '') {
            $alnum = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));
        }
        if ($alnum === '') {
            return [];
        }

        $parts = preg_split('/\s+/', $alnum) ?: [];

        return array_values(array_filter($parts, static fn(string $w): bool => $w !== ''));
    }

    /**
     * Emits length-bucketed 4-character prefix/suffix blocking keys so a 1–2 character typo anywhere
     * in a `>= 5`-character company name (either near the end or near the start) hits at least one ESR key.
     *
     * @return list<string>
     */
    private static function buildBlockingTokens(string $compact): array
    {
        $len = strlen($compact);
        if ($len < 5 || $len > 120) {
            return [];
        }

        $head = substr($compact, 0, 4);
        $tail = substr($compact, -4);
        $buckets = array_unique([max(5, $len - 1), $len, $len + 1]);
        $out = [];
        foreach ($buckets as $b) {
            $out[] = self::BLOCKING_PREFIX . 'h:' . $head . ':' . $b;
            if ($len >= 7) {
                $out[] = self::BLOCKING_PREFIX . 't:' . $tail . ':' . $b;
            }
        }

        return $out;
    }

    /**
     * @return array{score: int, reason: string}
     */
    private static function scoreEditDistance(string $leftCompact, string $rightCompact): array
    {
        $minLen = min(strlen($leftCompact), strlen($rightCompact));
        $maxLen = max(strlen($leftCompact), strlen($rightCompact));
        if ($minLen < 4 || $maxLen > 120 || ($maxLen - $minLen) > 2) {
            return ['score' => 0, 'reason' => 'none'];
        }

        $maxAllowedEdits = $minLen >= 7 ? 2 : 1;
        $distance = levenshtein($leftCompact, $rightCompact);
        if ($distance < 0 || $distance > $maxAllowedEdits) {
            return ['score' => 0, 'reason' => 'none'];
        }

        return [
            'score'  => $distance === 1 ? 85 : 75,
            'reason' => 'similar_name',
        ];
    }

    private static function transliterateToAsciiLower(string $value): string
    {
        $polishFolded = strtr($value, [
            "\u{0141}" => 'l',
            "\u{0142}" => 'l',
            "\u{00D8}" => 'o',
            "\u{00F8}" => 'o',
            "\u{00DF}" => 'ss',
        ]);
        $trans = Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
        if ($trans !== null) {
            $converted = $trans->transliterate($polishFolded);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }

        return mb_strtolower($polishFolded, 'UTF-8');
    }
}
