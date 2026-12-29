<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Service parsing rich text comments: @mentions, #record references, and emoji emoticons.
 *
 * Provides safe HTML transformation preserving XSS protection.
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
final readonly class CommentMentionParserService
{
    private const string ENCODING_UTF8 = 'UTF-8';
    private const array EMOTICON_MAP = [
        ':)'   => '😊',
        ':-)'  => '😊',
        ':D'   => '😃',
        ':-D'  => '😃',
        ';)'   => '😉',
        ';-)'  => '😉',
        ':P'   => '😋',
        ':-P'  => '😋',
        ':p'   => '😋',
        '<3'   => '❤️',
        '(y)'  => '👍',
        ':('   => '🙁',
        ':-('  => '🙁',
        ':o'   => '😮',
        ':-o'  => '😮',
        ':O'   => '😮',
        ':-O'  => '😮',
        '8)'   => '😎',
        '8-)'  => '😎',
    ];

    /**
     * Parses raw input text into safe, enhanced HTML with markdown, mentions, records and emoticons.
     *
     * @param string $rawText Raw user comment input.
     * @return string Safe sanitized HTML snippet.
     */
    public function parseToHtml(string $rawText): string
    {
        $escaped = htmlspecialchars(
            str_replace("\x1E", '', $rawText),
            ENT_QUOTES | ENT_SUBSTITUTE,
            self::ENCODING_UTF8
        );
        $tokens = [];
        $isolated = $this->isolateCodeAndLinks($escaped, $tokens, true);
        $formatted = $this->applyInlineMarkdown($isolated);
        $withEmoticons = $this->replaceEmoticons($formatted);
        $withMentions = $this->highlightMentions($withEmoticons);
        $withRecords = $this->highlightRecordReferencesInternal($withMentions, true);

        return nl2br($tokens === [] ? $withRecords : strtr($withRecords, $tokens));
    }

    /**
     * Parses safe markdown formatting elements into HTML tags.
     */
    public function parseMarkdown(string $text): string
    {
        $escaped = htmlspecialchars(str_replace("\x1E", '', $text), ENT_QUOTES | ENT_SUBSTITUTE, self::ENCODING_UTF8);
        $tokens = [];
        $isolated = $this->isolateCodeAndLinks($escaped, $tokens, false);
        $formatted = $this->applyInlineMarkdown($isolated);

        return $tokens === [] ? $formatted : strtr($formatted, $tokens);
    }

    /**
     * Isolates code blocks, inline code, bracketed record refs, and validated links behind ASCII-RS delimited tokens.
     *
     * @param array<string, string> $tokens
     */
    private function isolateCodeAndLinks(string $text, array &$tokens, bool $isolateBracketedRecords = false): string
    {
        $store = static function (string $html) use (&$tokens): string {
            $key = "\x1ECMT_" . count($tokens) . "\x1E";
            $tokens[$key] = $html;

            return $key;
        };

        // 1. Code blocks (```lang ... ```)
        $text = (string) preg_replace_callback(
            '/```(?:[\w\-]+)?\n?(.*?)\n?```/s',
            static fn(array $m): string => $store('<pre class="comment-code-block"><code>' . $m[1] . '</code></pre>'),
            $text
        );

        // 2. Inline code (`code`)
        $text = (string) preg_replace_callback(
            '/`([^`\n]+)`/',
            static fn(array $m): string => $store('<code class="comment-code-inline">' . $m[1] . '</code>'),
            $text
        );

        // 3. Bracketed record references #[Title] isolated BEFORE link/markdown/mention HTML generation
        if ($isolateBracketedRecords) {
            $text = (string) preg_replace_callback(
                '/(?<=^|\s)#\[([^\]\r\n\x1E]+)\]/u',
                fn(array $m): string => $store($this->renderRecordChip($m[1], $m[1])),
                $text
            );
        }

        // 4. Safe Markdown links [text](https://... or /single-slash-path) — blocks //evil and /\evil
        return (string) preg_replace_callback(
            '/\[([^\]\n]+)\]\(((?:https?:\/\/|\/(?![\/\\\\]))[^)\s"<>]+)\)/',
            fn(array $m): string => $store(
                '<a href="' . $m[2] . '" target="_blank" rel="noopener noreferrer" class="comment-link">'
                . $this->applyInlineMarkdown($m[1]) . '</a>'
            ),
            $text
        );
    }

    /**
     * Applies safe inline text decorators and blockquote formatting.
     */
    private function applyInlineMarkdown(string $text): string
    {
        // 4. Bold (**text**)
        $text = (string) preg_replace(
            '/\*\*([^\*\n]+)\*\*/',
            '<strong>$1</strong>',
            $text
        );

        // 5. Italic (*text*)
        $text = (string) preg_replace(
            '/(?<!\*)\*([^\*\n]+)\*(?!\*)/',
            '<em>$1</em>',
            $text
        );

        // 6. Underline (__text__)
        $text = (string) preg_replace(
            '/__([^_\n]+)__/',
            '<u>$1</u>',
            $text
        );

        // 7. Strikethrough (~text~ or ~~text~~)
        $text = (string) preg_replace(
            '/~{1,2}([^~\n]+)~{1,2}/',
            '<del>$1</del>',
            $text
        );

        // 8. Blockquote (> text)
        return (string) preg_replace(
            '/(?<=^|\n)&gt;\s?(.*)/',
            '<blockquote class="comment-blockquote">$1</blockquote>',
            $text
        );
    }

    /**
     * Alias for parseToHtml.
     */
    public function parseContent(string $rawText): string
    {
        return $this->parseToHtml($rawText);
    }

    /**
     * Replaces classic ASCII text smileys with Unicode emoji characters.
     */
    public function replaceEmoticons(string $text): string
    {
        return str_replace(array_keys(self::EMOTICON_MAP), array_values(self::EMOTICON_MAP), $text);
    }

    /**
     * Converts @username or @firstname_lastname into highlighted mention chips.
     */
    public function highlightMentions(string $text): string
    {
        return (string) preg_replace(
            '/(?<=^|\s)@([a-zA-Z0-9_\.\-\p{L}]+)/u',
            '<span class="comment-mention"><i class="bi bi-at" aria-hidden="true"></i>$1</span>',
            $text
        );
    }

    /**
     * Converts #RECORD-123, #Record_Title, or #[Record Title] references into styled record chips.
     */
    public function highlightRecordReferences(string $text): string
    {
        return $this->highlightRecordReferencesInternal($text, false);
    }

    private function highlightRecordReferencesInternal(string $text, bool $preservePlaceholders): string
    {
        $bracketPattern = $preservePlaceholders
            ? '/(?<=^|\s)#\[([^\]\r\n\x1E]+)\]/u'
            : '/(?<=^|\s)#\[([^\]\r\n]+)\]/u';

        // 1. Bracketed references: #[Title with spaces]
        $text = (string) preg_replace_callback(
            $bracketPattern,
            fn(array $matches): string => $this->renderRecordChip($matches[1], $matches[1]),
            $text
        );

        // 2. Standard token references: #Record_Title or #123
        $withStandard = (string) preg_replace_callback(
            '/(?<=^|\s)#([\p{L}\p{N}_\.\-\/]+)/u',
            function (array $matches): string {
                $ref = $matches[1];
                $display = str_replace('_', ' ', $ref);

                return $this->renderRecordChip($ref, $display);
            },
            $text
        );

        return $preservePlaceholders
            ? $withStandard
            : (string) preg_replace('/\x1ECMT_\d+\x1E|\x1E/', '', $withStandard);
    }

    private function renderRecordChip(string $rawRef, string $rawDisplay): string
    {
        $plainRef = $this->sanitizePlainChipText($rawRef);
        $plainDisplay = $this->sanitizePlainChipText($rawDisplay);
        $safeRef = htmlspecialchars($plainRef, ENT_QUOTES | ENT_SUBSTITUTE, self::ENCODING_UTF8);
        $safeDisplay = htmlspecialchars($plainDisplay, ENT_QUOTES | ENT_SUBSTITUTE, self::ENCODING_UTF8);

        return '<span class="comment-record-ref" data-ref="' . $safeRef . '">'
            . '<i class="bi bi-hash" aria-hidden="true"></i>' . $safeDisplay
            . '</span>';
    }

    private function sanitizePlainChipText(string $value): string
    {
        $withoutPlaceholders = (string) preg_replace('/\x1ECMT_\d+\x1E|\x1E/', '', $value);
        $withoutTags = strip_tags($withoutPlaceholders);

        return html_entity_decode($withoutTags, ENT_QUOTES | ENT_SUBSTITUTE, self::ENCODING_UTF8);
    }

    /**
     * Extracts all distinct mention tokens (@token) from raw or formatted text.
     *
     * @param string $text Input text.
     * @return array<int, string> List of lowercased tokens without the '@' prefix.
     */
    public function extractMentionTokens(string $text): array
    {
        if (preg_match_all('/(?<=^|\s)@([a-zA-Z0-9_\.\-\p{L}]+)/u', $text, $matches)) {
            return array_values(array_unique(array_map('mb_strtolower', $matches[1])));
        }

        return [];
    }

    /**
     * Extracts distinct `#record` reference tokens (`#[Title]`, `#module:id`, `#Record_Title`) outside code/URLs.
     *
     * @return list<string>
     */
    public function extractRecordReferenceTokens(string $text): array
    {
        $stripped = (string) preg_replace('/```[\s\S]*?```|`[^`\n]+`/u', ' ', $text);
        $stripped = (string) preg_replace('/\[[^\]\n]+\]\([^)\s"<>]+\)/u', ' ', $stripped);
        $found = [];

        if (preg_match_all('/(?<=^|\s)#\[([^\]\r\n]{1,191})\]/u', $stripped, $bracketMatches) > 0) {
            foreach ($bracketMatches[1] as $raw) {
                $clean = trim($this->sanitizePlainChipText($raw));
                if ($clean !== '') {
                    $found[] = $clean;
                }
            }
            $stripped = (string) preg_replace('/(?<=^|\s)#\[[^\]\r\n]{1,191}\]/u', ' ', $stripped);
        }

        if (preg_match_all('/(?<=^|\s)#([\p{L}\p{N}_:\.\-\/]{2,191})/u', $stripped, $stdMatches) > 0) {
            foreach ($stdMatches[1] as $raw) {
                $clean = trim($raw, " \t\n\r\0\x0B.,;:!?");
                if ($clean !== '' && !ctype_digit($clean)) {
                    $found[] = $clean;
                }
            }
        }

        return array_values(array_unique($found));
    }
}
