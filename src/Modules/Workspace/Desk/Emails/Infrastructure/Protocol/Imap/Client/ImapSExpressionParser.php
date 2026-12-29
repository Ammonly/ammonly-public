<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tokenizes and parses RFC 3501 IMAP parenthesized S-expressions (such as `BODYSTRUCTURE` and `THREAD`).
 */
final readonly class ImapSExpressionParser
{
    /**
     * Extracts a balanced `(...)` S-expression following `$keyword` inside an IMAP response block.
     */
    public function extractNamedExpression(string $fetchBlock, string $keyword): ?string
    {
        $pos = stripos($fetchBlock, $keyword);
        $openPos = $pos !== false ? strpos($fetchBlock, '(', $pos) : false;
        if ($openPos === false) {
            return null;
        }

        $closePos = $this->findBalancedCloseParen($fetchBlock, $openPos);
        if ($closePos === null) {
            return null;
        }

        return substr($fetchBlock, $openPos, $closePos - $openPos + 1);
    }

    private function findBalancedCloseParen(string $text, int $openPos): ?int
    {
        $depth = 0;
        $inQuote = false;
        $len = strlen($text);
        $i = $openPos;
        while ($i < $len) {
            $ch = $text[$i];
            if ($inQuote) {
                $inQuote = !($ch === '"' && $text[$i - 1] !== '\\');
                $i++;
                continue;
            }
            if ($ch === '{') {
                [, $nextPos] = $this->readSynchronizedLiteral($text, $i, $len);
                if ($nextPos !== null) {
                    $i = $nextPos;
                    continue;
                }
            }
            if ($ch === '"') {
                $inQuote = true;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && --$depth === 0) {
                return $i;
            }
            $i++;
        }

        return null;
    }

    /**
     * Parses a parenthesized IMAP S-expression string into nested PHP arrays (`NIL` -> `null`).
     *
     * @return array<int, mixed>
     */
    public function parseExpression(string $expr): array
    {
        $tokens = $this->tokenize($expr);
        $pos = 0;
        $parsed = $this->parseList($tokens, $pos);

        return is_array($parsed) ? $parsed : [];
    }

    /** @return list<string> */
    private function tokenize(string $expr): array
    {
        $tokens = [];
        $len = strlen($expr);
        $i = 0;
        while ($i < $len) {
            if (ctype_space($expr[$i])) {
                $i++;
                continue;
            }
            [$tok, $next] = $this->readNextToken($expr, $i, $len);
            $tokens[] = $tok;
            $i = $next;
        }

        return $tokens;
    }

    /** @return array{0: string, 1: int} */
    private function readNextToken(string $expr, int $i, int $len): array
    {
        $ch = $expr[$i];
        if ($ch === '(' || $ch === ')' || $ch === '"') {
            return $ch === '"' ? $this->readQuotedToken($expr, $i + 1, $len) : [$ch, $i + 1];
        }
        [$litVal, $litNext] = $ch === '{' ? $this->readSynchronizedLiteral($expr, $i, $len) : [null, null];
        if ($litNext !== null && $litVal !== null) {
            return [$litVal, $litNext];
        }
        $end = $i;
        while ($end < $len && !ctype_space($expr[$end]) && $expr[$end] !== '(' && $expr[$end] !== ')') {
            $end++;
        }

        return [substr($expr, $i, $end - $i), $end];
    }

    /** @return array{0: string, 1: int} */
    private function readQuotedToken(string $expr, int $start, int $len): array
    {
        $buf = '';
        $i = $start;
        while ($i < $len) {
            $c = $expr[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $buf .= $expr[$i + 1];
                $i += 2;
                continue;
            }
            if ($c === '"') {
                return [$buf, $i + 1];
            }
            $buf .= $c;
            $i++;
        }

        return [$buf, $len];
    }

    /** @return array{0: string|null, 1: int|null} */
    private function readSynchronizedLiteral(string $text, int $offset, int $len): array
    {
        $slice = substr($text, $offset, 32);
        if (preg_match('/^\{(\d+)\}\r?\n/', $slice, $m) !== 1) {
            return [null, null];
        }
        $byteLen = (int) $m[1];
        $dataStart = $offset + strlen($m[0]);
        $dataEnd = min($len, $dataStart + $byteLen);

        return [substr($text, $dataStart, $dataEnd - $dataStart), $dataEnd];
    }

    /**
     * @param list<string> $tokens
     * @return mixed
     */
    private function parseList(array $tokens, int &$pos): mixed
    {
        $count = count($tokens);
        if ($pos >= $count) {
            return null;
        }
        $tok = $tokens[$pos++];
        if ($tok !== '(') {
            return strtoupper($tok) === 'NIL' ? null : $tok;
        }
        $list = [];
        while ($pos < $count && $tokens[$pos] !== ')') {
            $list[] = $this->parseList($tokens, $pos);
        }
        if ($pos < $count && $tokens[$pos] === ')') {
            $pos++;
        }

        return $list;
    }
}
