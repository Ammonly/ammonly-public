<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Parses plain-text and Markdown license documents into structured, XSS-safe block ASTs for Twig rendering.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
final readonly class LicenseDocumentFormatter
{
    private const string TYPE_HEADING = 'heading';
    private const string TYPE_PARAGRAPH = 'paragraph';
    private const string TYPE_CALLOUT = 'callout';
    private const string TYPE_KV_LIST = 'kv_list';
    private const string TYPE_UL = 'ul';
    private const string TYPE_OL = 'ol';
    private const string TYPE_TABLE = 'table';

    /**
     * Parses Business Source License 1.1 text (EN or PL) into metadata definitions and clause blocks.
     *
     * @return list<array<string, mixed>>
     */
    public function formatBusl(string $text): array
    {
        $normalized = str_replace("\r\n", "\n", trim($text));
        if ($normalized === '') {
            return [];
        }

        $parts = preg_split('/\n--\s*([^-\n]+?)\s*--\n/u', $normalized, 2, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts) || count($parts) < 3) {
            return $this->parsePlainParagraphs($normalized);
        }

        $blocks = $this->parseBuslHeaderSection($parts[0]);
        $blocks[] = [
            'type'  => self::TYPE_HEADING,
            'level' => 4,
            'runs'  => $this->parseInlineRuns(trim($parts[1])),
        ];

        return [...$blocks, ...$this->parsePlainParagraphs($parts[2])];
    }

    /**
     * Parses Markdown commercial terms or summaries into headings, lists, tables, and paragraphs.
     *
     * @return list<array<string, mixed>>
     */
    public function formatMarkdown(string $markdown): array
    {
        $lines = preg_split('/\r?\n/', trim($markdown)) ?: [];
        $blocks = [];
        $count = count($lines);
        $index = 0;

        while ($index < $count) {
            $trimmed = trim($lines[$index]);
            if ($trimmed === '' || $trimmed === '---') {
                $index++;
                continue;
            }

            [$block, $nextIndex] = $this->consumeMarkdownBlock($lines, $index, $count);
            if ($block !== null) {
                $blocks[] = $block;
            }
            $index = $nextIndex;
        }

        return $blocks;
    }

    /**
     * Parses GNU General Public License v3.0 plain text into unwrapped headings, clauses, and disclaimers.
     *
     * @return list<array<string, mixed>>
     */
    public function formatGpl(string $text): array
    {
        $chunks = preg_split('/\r?\n\s*\r?\n/', trim($text)) ?: [];
        $blocks = [];

        foreach ($chunks as $chunk) {
            $clean = trim((string) preg_replace('/\s+/u', ' ', trim($chunk)));
            if ($clean === '') {
                continue;
            }
            $blocks[] = $this->classifyGplChunk($clean, !str_contains(trim($chunk), "\n"));
        }

        return $blocks;
    }

    /**
     * Tokenizes inline **bold** and `code` spans without raw HTML.
     *
     * @return list<array{kind: string, text: string}>
     */
    public function parseInlineRuns(string $text): array
    {
        $parts = preg_split(
            '/(\*\*[^*]+\*\*|`[^`]+`)/u',
            $text,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        ) ?: [];

        $runs = [];
        foreach ($parts as $part) {
            if (str_starts_with($part, '**') && str_ends_with($part, '**') && strlen($part) > 4) {
                $runs[] = ['kind' => 'strong', 'text' => substr($part, 2, -2)];
            } elseif (str_starts_with($part, '`') && str_ends_with($part, '`') && strlen($part) > 2) {
                $runs[] = ['kind' => 'code', 'text' => substr($part, 1, -1)];
            } else {
                $runs[] = ['kind' => 'text', 'text' => $part];
            }
        }

        return $runs;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseBuslHeaderSection(string $headerText): array
    {
        $lines = preg_split('/\n/', trim($headerText)) ?: [];
        $blocks = [];
        $kvItems = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^([^:]{2,60}):\s+(.+)$/u', $trimmed, $match) === 1) {
                $kvItems[] = [
                    'label' => trim($match[1]),
                    'runs'  => $this->parseInlineRuns(trim($match[2])),
                ];
            } else {
                $blocks[] = [
                    'type'  => self::TYPE_HEADING,
                    'level' => 3,
                    'runs'  => $this->parseInlineRuns($trimmed),
                ];
            }
        }

        if ($kvItems !== []) {
            $blocks[] = ['type' => self::TYPE_KV_LIST, 'items' => $kvItems];
        }

        return $blocks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parsePlainParagraphs(string $bodyText): array
    {
        $chunks = preg_split('/\n\s*\n/', trim($bodyText)) ?: [];
        $blocks = [];

        foreach ($chunks as $chunk) {
            $clean = trim((string) preg_replace('/\s+/u', ' ', trim($chunk)));
            if ($clean === '') {
                continue;
            }
            $type = $this->isDisclaimerParagraph($clean) ? self::TYPE_CALLOUT : self::TYPE_PARAGRAPH;
            $blocks[] = ['type' => $type, 'runs' => $this->parseInlineRuns($clean)];
        }

        return $blocks;
    }

    /**
     * @param list<string> $lines
     * @return array{0: array<string, mixed>|null, 1: int}
     */
    private function consumeMarkdownBlock(array $lines, int $index, int $count): array
    {
        $trimmed = trim($lines[$index]);

        if (preg_match('/^(#{1,4})\s+(.+)$/u', $trimmed, $hMatch) === 1) {
            $level = min(5, strlen($hMatch[1]) + 2);
            return [[
                'type'  => self::TYPE_HEADING,
                'level' => $level,
                'runs'  => $this->parseInlineRuns(trim($hMatch[2])),
            ], $index + 1];
        }

        if (str_starts_with($trimmed, '|')) {
            $result = $this->consumeTableBlock($lines, $index, $count);
        } elseif (preg_match('/^(?:[*+-]|\d+\.)\s+/u', $trimmed) === 1) {
            $result = $this->consumeListBlock($lines, $index, $count);
        } else {
            $result = $this->consumeParagraphBlock($lines, $index, $count);
        }

        return $result;
    }

    /**
     * @param list<string> $lines
     * @return array{0: array<string, mixed>|null, 1: int}
     */
    private function consumeTableBlock(array $lines, int $index, int $count): array
    {
        $rawRows = [];
        while ($index < $count && str_starts_with(trim($lines[$index]), '|')) {
            $rawRows[] = trim($lines[$index]);
            $index++;
        }

        $parsedRows = [];
        foreach ($rawRows as $rawRow) {
            if (preg_match('/^\|[\s:|-]+\|$/', $rawRow) === 1) {
                continue;
            }
            $cells = array_map('trim', explode('|', trim($rawRow, '|')));
            $parsedRows[] = array_map(fn(string $cell): array => $this->parseInlineRuns($cell), $cells);
        }

        if ($parsedRows === []) {
            return [null, $index];
        }

        $headers = array_shift($parsedRows);
        return [[
            'type'    => self::TYPE_TABLE,
            'headers' => $headers,
            'rows'    => $parsedRows,
        ], $index];
    }

    /**
     * @param list<string> $lines
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function consumeListBlock(array $lines, int $index, int $count): array
    {
        $isOrdered = preg_match('/^\d+\.\s+/u', trim($lines[$index])) === 1;
        $markerPattern = $isOrdered ? '/^\d+\.\s+(.+)$/u' : '/^[*+-]\s+(.+)$/u';
        $items = [];

        while ($index < $count) {
            $trimmed = trim($lines[$index]);
            if ($trimmed === '') {
                break;
            }
            if (preg_match($markerPattern, $trimmed, $match) === 1) {
                $items[] = trim($match[1]);
                $index++;
            } elseif ($items !== [] && !$this->isStructuralMarkdownLine($trimmed)) {
                $items[count($items) - 1] .= ' ' . $trimmed;
                $index++;
            } else {
                break;
            }
        }

        $runItems = array_map(fn(string $item): array => $this->parseInlineRuns($item), $items);
        return [[
            'type'  => $isOrdered ? self::TYPE_OL : self::TYPE_UL,
            'items' => $runItems,
        ], $index];
    }

    /**
     * @param list<string> $lines
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function consumeParagraphBlock(array $lines, int $index, int $count): array
    {
        $buffer = [];
        while ($index < $count) {
            $trimmed = trim($lines[$index]);
            if ($trimmed === '' || $this->isStructuralMarkdownLine($trimmed)) {
                break;
            }
            $buffer[] = $trimmed;
            $index++;
        }

        $joined = implode(' ', $buffer);
        return [[
            'type' => self::TYPE_PARAGRAPH,
            'runs' => $this->parseInlineRuns($joined),
        ], $index];
    }

    private function isStructuralMarkdownLine(string $trimmed): bool
    {
        return $trimmed === '---'
            || str_starts_with($trimmed, '#')
            || str_starts_with($trimmed, '|')
            || preg_match('/^(?:[*+-]|\d+\.)\s+/u', $trimmed) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function classifyGplChunk(string $clean, bool $isSingleLine): array
    {
        $isSectionHeading = $isSingleLine && (
            preg_match('/^(?:\d+\.\s+.+\.|Preamble|TERMS AND CONDITIONS|END OF TERMS AND CONDITIONS)$/u', $clean) === 1
            || str_starts_with($clean, 'GNU GENERAL PUBLIC LICENSE')
            || str_starts_with($clean, 'How to Apply These Terms')
        );

        if ($isSectionHeading) {
            return ['type' => self::TYPE_HEADING, 'level' => 4, 'runs' => $this->parseInlineRuns($clean)];
        }

        $type = $this->isDisclaimerParagraph($clean) ? self::TYPE_CALLOUT : self::TYPE_PARAGRAPH;
        return ['type' => $type, 'runs' => $this->parseInlineRuns($clean)];
    }

    private function isDisclaimerParagraph(string $text): bool
    {
        if (mb_strlen($text) < 60) {
            return false;
        }
        $lettersOnly = (string) preg_replace('/\P{L}/u', '', $text);
        if ($lettersOnly === '') {
            return false;
        }

        return $lettersOnly === mb_strtoupper($lettersOnly);
    }
}
