<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Quote-aware lexical scanner for SQL DDL and streaming SQL backup files.
 *
 * Properly tracks single quotes, double quotes, backticks, backslash escapes ('abc\\', 'abc\''),
 * doubled quotes (''), line comments (--), and block comments without corrupting string literals.
 *
 * @package App\Core\Updater\Service
 */
final class SqlQuoteScanner
{
    /**
     * Strips SQL line (--) and block comments only when outside quoted identifiers or string literals.
     */
    public function stripComments(string $sql): string
    {
        $out = '';
        $quote = '';
        $escape = false;
        $len = strlen($sql);
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            if ($quote !== '') {
                $out .= $ch;
                [$quote, $escape, $i] = $this->advanceQuotedChar($sql, $i, $len, $ch, $quote, $escape, $out);
                $i++;
                continue;
            }
            $nextPos = $this->trySkipComment($sql, $i, $len, $out);
            if ($nextPos !== null) {
                $i = $nextPos;
                continue;
            }
            if ($this->isQuoteDelimiter($ch)) {
                $quote = $ch;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /**
     * Splits SQL text by a single-character top-level delimiter (e.g. ';' or ',') outside quotes and parentheses.
     *
     * @return list<string>
     */
    public function splitTopLevel(string $input, string $delimiter): array
    {
        $items = [];
        $current = '';
        $depth = 0;
        $quote = '';
        $escape = false;
        $len = strlen($input);

        for ($i = 0; $i < $len; $i++) {
            $ch = $input[$i];
            if ($quote !== '') {
                $current .= $ch;
                [$quote, $escape, $i] = $this->advanceQuotedChar($input, $i, $len, $ch, $quote, $escape, $current);
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && $depth > 0) {
                $depth--;
            } elseif ($depth === 0 && $ch === $delimiter) {
                if (trim($current) !== '') {
                    $items[] = trim($current);
                }
                $current = '';
                continue;
            }
            $current .= $ch;
        }

        if (trim($current) !== '') {
            $items[] = trim($current);
        }

        return $items;
    }

    /**
     * Extracts the substring enclosed by the outer '(' at $openParenPos and its matching ')'.
     */
    public function extractParenthesizedBody(string $sql, int $openParenPos): ?string
    {
        $len = strlen($sql);
        if ($openParenPos >= $len || $sql[$openParenPos] !== '(') {
            return null;
        }

        $depth = 1;
        $quote = '';
        $escape = false;
        $sink = '';

        for ($i = $openParenPos + 1; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($quote !== '') {
                [$quote, $escape, $i] = $this->advanceQuotedChar($sql, $i, $len, $ch, $quote, $escape, $sink);
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($sql, $openParenPos + 1, $i - $openParenPos - 1);
                }
            }
        }

        return null;
    }

    /**
     * Feeds a streamed line into the stateful SQL statement splitter, returning completed statements.
     *
     * @param array{current: string, quote: string, escape: bool, blockComment: bool} $state
     * @return list<string>
     */
    public function consumeStreamLine(string $line, array &$state): array
    {
        $completed = [];
        $len = strlen($line);
        $i = 0;

        while ($i < $len) {
            $nextPos = $this->advanceBlockOrQuotedStream($line, $i, $len, $state);
            if ($nextPos !== null) {
                $i = $nextPos;
                continue;
            }
            if ($this->isDashCommentAt($line, $i, $len)) {
                if ($state['current'] !== '') {
                    $state['current'] .= "\n";
                }
                break;
            }
            if ($line[$i] === '/' && $i + 1 < $len && $line[$i + 1] === '*') {
                $state['blockComment'] = true;
                $i += 2;
                continue;
            }
            $this->consumeUnquotedStreamChar($line[$i], $state, $completed);
            $i++;
        }

        return $completed;
    }

    public function collapseWhitespaceOutsideQuotes(string $input): string
    {
        $parts = preg_split("/('(?:\\\\.|[^'\\\\])*'|\"(?:\\\\.|[^\"\\\\])*\"|`[^`]*`)/s", $input, -1, 2);
        if ($parts === false) {
            return $input;
        }

        $out = '';
        foreach ($parts as $idx => $part) {
            $out .= ($idx % 2 === 1) ? $part : (string) preg_replace('/\s+/', ' ', $part);
        }

        return trim($out);
    }

    public function normalizeTypeOutsideQuotes(string $input): string
    {
        $parts = preg_split("/('(?:\\\\.|''|[^'])*'|\"(?:\\\\.|\"\"|[^\"])*\")/", $input, -1, 2);
        if ($parts === false) {
            return strtoupper($input);
        }

        $out = '';
        foreach ($parts as $idx => $part) {
            if ($idx % 2 === 1) {
                $out .= $part;
                continue;
            }
            $seg = strtoupper((string) preg_replace('/\s+/', ' ', $part));
            $seg = (string) preg_replace(['/\s*,\s*/', '/\s*\(\s*/', '/\s*\)/'], [',', '(', ')'], $seg);
            $out .= $seg;
        }

        return trim($out);
    }

    private function isQuoteDelimiter(string $ch): bool
    {
        return $ch === "'" || $ch === '"' || $ch === '`';
    }

    private function trySkipComment(string $sql, int $i, int $len, string &$out): ?int
    {
        if ($this->isDashCommentAt($sql, $i, $len)) {
            $nl = strpos($sql, "\n", $i + 2);
            if ($nl !== false) {
                $out .= "\n";
            }

            return $nl === false ? $len : $nl + 1;
        }
        if ($sql[$i] === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);

            return $end === false ? $len : $end + 2;
        }

        return null;
    }

    /**
     * @param array{current: string, quote: string, escape: bool, blockComment: bool} $state
     */
    private function advanceBlockOrQuotedStream(string $line, int $i, int $len, array &$state): ?int
    {
        $ch = $line[$i];
        if ($state['blockComment']) {
            $closed = $ch === '*' && $i + 1 < $len && $line[$i + 1] === '/';
            if ($closed) {
                $state['blockComment'] = false;
            }

            return $closed ? $i + 2 : $i + 1;
        }
        if ($state['quote'] !== '') {
            $state['current'] .= $ch;
            [$state['quote'], $state['escape'], $lastIdx] = $this->advanceQuotedChar(
                $line,
                $i,
                $len,
                $ch,
                $state['quote'],
                $state['escape'],
                $state['current']
            );

            return $lastIdx + 1;
        }

        return null;
    }

    /**
     * @param array{current: string, quote: string, escape: bool, blockComment: bool} $state
     * @param list<string> $completed
     */
    private function consumeUnquotedStreamChar(string $ch, array &$state, array &$completed): void
    {
        if ($this->isQuoteDelimiter($ch)) {
            $state['quote'] = $ch;
            $state['current'] .= $ch;

            return;
        }
        if ($ch !== ';') {
            $state['current'] .= $ch;

            return;
        }
        if (trim($state['current']) !== '') {
            $completed[] = trim($state['current']);
        }
        $state['current'] = '';
    }

    private function isDashCommentAt(string $sql, int $pos, int $len): bool
    {
        if ($sql[$pos] !== '-' || $pos + 1 >= $len || $sql[$pos + 1] !== '-') {
            return false;
        }

        return $pos + 2 >= $len || ctype_space($sql[$pos + 2]) || $sql[$pos + 2] === '-';
    }

    /** @return array{0: string, 1: bool, 2: int} */
    private function advanceQuotedChar(
        string $sql,
        int $i,
        int $len,
        string $ch,
        string $quote,
        bool $escape,
        string &$out
    ): array {
        if ($escape || ($ch === '\\' && $quote !== '`')) {
            return [$quote, !$escape, $i];
        }
        if ($ch !== $quote) {
            return [$quote, false, $i];
        }
        $isDoubled = $i + 1 < $len && $sql[$i + 1] === $quote;
        if ($isDoubled) {
            $out .= $quote;
        }

        return $isDoubled ? [$quote, false, $i + 1] : ['', false, $i];
    }
}
