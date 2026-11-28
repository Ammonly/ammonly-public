<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalizer, multi-word tokenizer, European diacritic folder, and SQL LIKE escaper for SmartSearch 2.0.
 */
final readonly class ShopSearchNormalizer
{
    private const string WHITESPACE_REGEX = '/\s+/u';

    /**
     * Folds European diacritics (including L-stroke U+0142) to lowercase ASCII-friendly text.
     */
    public static function foldDiacritics(string $text): string
    {
        $map = [
            "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l', "\u{0144}" => 'n',
            "\u{00f3}" => 'o', "\u{015b}" => 's', "\u{017a}" => 'z', "\u{017c}" => 'z',
            "\u{0104}" => 'a', "\u{0106}" => 'c', "\u{0118}" => 'e', "\u{0141}" => 'l', "\u{0143}" => 'n',
            "\u{00d3}" => 'o', "\u{015a}" => 's', "\u{0179}" => 'z', "\u{017b}" => 'z',
            "\u{00e4}" => 'a', "\u{00f6}" => 'o', "\u{00fc}" => 'u', "\u{00df}" => 'ss',
            "\u{00c4}" => 'a', "\u{00d6}" => 'o', "\u{00dc}" => 'u',
            "\u{00e9}" => 'e', "\u{00e8}" => 'e', "\u{00ea}" => 'e', "\u{00e1}" => 'a', "\u{00ed}" => 'i',
        ];
        $folded = mb_strtolower(strtr(trim($text), $map), 'UTF-8');
        $clean = (string) preg_replace('/[^\p{L}\p{N}\s._-]+/u', ' ', $folded);

        return trim((string) preg_replace(self::WHITESPACE_REGEX, ' ', $clean));
    }

    /**
     * Strips hyphens, spaces, and dots from SKU / EAN identifiers for separator-agnostic matching.
     */
    public static function normalizeSkuToken(string $raw): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $raw));
    }

    /**
     * Splits a user query into up to 6 distinct meaningful tokens.
     *
     * @return list<string>
     */
    public static function tokenize(string $query, int $maxTokens = 6): array
    {
        $clean = trim((string) preg_replace(self::WHITESPACE_REGEX, ' ', mb_strtolower(trim($query), 'UTF-8')));
        if ($clean === '') {
            return [];
        }
        $parts = preg_split('/[\s,;]+/u', $clean) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            $tok = trim($part);
            if ($tok !== '' && !in_array($tok, $tokens, true)) {
                $tokens[] = $tok;
            }
            if (count($tokens) >= $maxTokens) {
                break;
            }
        }

        return $tokens;
    }

    /**
     * Escapes `%`, `_`, and `!` wildcards for safe SQL `LIKE :p ESCAPE '!'` predicates.
     */
    public static function escapeLike(string $term): string
    {
        return strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    /**
     * Builds character 3-grams for typo-tolerant candidate ranking.
     *
     * @return list<string>
     */
    public static function buildTrigrams(string $text): array
    {
        $folded = (string) preg_replace(self::WHITESPACE_REGEX, '', self::foldDiacritics($text));
        $len = mb_strlen($folded, 'UTF-8');
        if ($len < 3) {
            return $folded !== '' ? [$folded] : [];
        }
        $grams = [];
        for ($i = 0; $i <= $len - 3; $i++) {
            $gram = mb_substr($folded, $i, 3, 'UTF-8');
            if (!in_array($gram, $grams, true)) {
                $grams[] = $gram;
            }
        }

        return $grams;
    }
}
