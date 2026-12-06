<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Search\Domain\Model\SearchMode;

/**
 * Translates a search term of a word-based mode into a full-text boolean query.
 *
 * The word modes (smart, all words, any word, partial) match the beginning of words, which a full-text index
 * answers without reading the table. The exact-phrase mode matches a character sequence anywhere in a field and
 * cannot use the index, so it is never translated. A term is also left to the substring path when the index
 * could not answer it faithfully: a word shorter than the indexed minimum, a word with punctuation (an e-mail
 * address, a document number) or a quoted phrase.
 *
 * @package App\Core\Search\Application\Service
 */
final readonly class FulltextBooleanQueryBuilder
{
    private const int MAX_TOKEN_LENGTH = 84;
    private const string WORD_PATTERN = '/^[\p{L}\p{N}]+$/u';
    private const string REGEX_WHITESPACE = '/\s+/';

    public function __construct(private SearchQueryParser $parser = new SearchQueryParser())
    {
    }

    /** @return string|null The boolean query, or null when the term has to be matched as a substring. */
    public function build(string $term, SearchMode $mode, int $minTokenLength): ?string
    {
        $groups = $this->classify($term, $mode);
        if ($groups === null || ($groups['required'] === [] && $groups['optional'] === [])) {
            return null;
        }
        $parts = [];
        foreach (['required' => '+', 'optional' => '', 'excluded' => '-'] as $group => $operator) {
            foreach ($groups[$group] as $word) {
                if (!$this->isIndexedWord($word, $minTokenLength)) {
                    return null;
                }
                $parts[] = $operator . $word . '*';
            }
        }

        return implode(' ', $parts);
    }

    /** @return array{required: list<string>, optional: list<string>, excluded: list<string>}|null */
    private function classify(string $term, SearchMode $mode): ?array
    {
        if ($mode === SearchMode::EXACT_PHRASE) {
            return null;
        }
        if ($mode === SearchMode::SMART) {
            $parsed = $this->parser->parse($term);

            return $parsed['phrases'] !== [] ? null : [
                'required' => [...$parsed['required'], ...$parsed['words']],
                'optional' => [],
                'excluded' => $parsed['excluded'],
            ];
        }
        $words = $this->splitWords($term, $mode === SearchMode::PARTIAL);

        return $mode === SearchMode::WORDS_OR
            ? ['required' => [], 'optional' => $words, 'excluded' => []]
            : ['required' => $words, 'optional' => [], 'excluded' => []];
    }

    /** @return list<string> */
    private function splitWords(string $term, bool $stripTrailingWildcard): array
    {
        $words = [];
        foreach (preg_split(self::REGEX_WHITESPACE, trim($term)) ?: [] as $word) {
            $clean = $stripTrailingWildcard ? rtrim($word, '*') : $word;
            if ($clean !== '') {
                $words[] = $clean;
            }
        }

        return $words;
    }

    private function isIndexedWord(string $word, int $minTokenLength): bool
    {
        $length = mb_strlen($word);

        return $length >= $minTokenLength
            && $length <= self::MAX_TOKEN_LENGTH
            && preg_match(self::WORD_PATTERN, $word) === 1;
    }
}
