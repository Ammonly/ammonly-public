<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Formatter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Formats incoming `text/plain`, `text/markdown` (Roundcube 1.7 parity), `message/delivery-status`
 * DSN reports, and embedded `message/rfc822` headers into clean, BiDi-aware HTML fragments.
 */
final readonly class PlainTextAndMarkdownMailFormatter
{
    private const string CLOSE_BLOCKQUOTE = '</blockquote>';
    private const string CLOSE_DIV = '</div>';
    private const string CLOSE_UL = '</ul>';

    /**
     * Converts plain-text email content into rich HTML with safe URL/email linkification,
     * `dir="auto"` BiDi paragraph isolation, and nested `>` blockquote grouping.
     */
    public function formatPlainTextToHtml(string $plainText): string
    {
        if (trim($plainText) === '') {
            return '';
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $plainText));
        $htmlParts = [];
        $currentQuoteDepth = 0;

        foreach ($lines as $line) {
            [$depth, $content] = $this->extractQuoteDepth($line);
            $this->transitionQuoteDepth($currentQuoteDepth, $depth, $htmlParts);
            $escaped = $this->linkifyEscapedLine(htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $htmlParts[] = '<div dir="auto">' . ($escaped !== '' ? $escaped : '<br>') . self::CLOSE_DIV;
        }
        $this->transitionQuoteDepth($currentQuoteDepth, 0, $htmlParts);

        return '<div class="mail-plain-formatted" dir="auto">' . implode("\n", $htmlParts) . self::CLOSE_DIV;
    }

    /** @param list<string> $htmlParts */
    private function transitionQuoteDepth(int &$current, int $target, array &$htmlParts): void
    {
        while ($current < $target) {
            $current++;
            $open = $current === 1
                ? '<details open class="mail-quote-details"><summary class="mail-quote-summary">⋯</summary>'
                : '';
            $htmlParts[] = $open . sprintf('<blockquote class="mail-quote mail-quote-d%d" dir="auto">', $current);
        }
        while ($current > $target) {
            $htmlParts[] = self::CLOSE_BLOCKQUOTE . ($current === 1 ? '</details>' : '');
            $current--;
        }
    }

    /** Converts RFC 7763 `text/markdown` email bodies into sanitized semantic HTML. */
    public function formatMarkdownToHtml(string $markdown): string
    {
        if (trim($markdown) === '') {
            return '';
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
        $out = [];
        $inCodeFence = false;
        $codeBuffer = [];
        $inList = false;

        foreach ($lines as $line) {
            if (str_starts_with(trim($line), '```')) {
                $this->toggleCodeFence($inCodeFence, $inList, $codeBuffer, $out);
                continue;
            }
            if ($inCodeFence) {
                $codeBuffer[] = htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                continue;
            }
            $out[] = $this->renderMarkdownLine($line, $inList);
        }

        if ($inCodeFence && $codeBuffer !== []) {
            $out[] = '<pre dir="ltr"><code>' . implode("\n", $codeBuffer) . '</code></pre>';
        }
        if ($inList) {
            $out[] = self::CLOSE_UL;
        }

        return '<div class="mail-markdown-formatted" dir="auto">' . implode("\n", array_filter($out)) . self::CLOSE_DIV;
    }

    /**
     * @param list<string> $codeBuffer
     * @param list<string> $out
     */
    private function toggleCodeFence(bool &$inCodeFence, bool &$inList, array &$codeBuffer, array &$out): void
    {
        if ($inList) {
            $out[] = self::CLOSE_UL;
            $inList = false;
        }
        if ($inCodeFence) {
            $out[] = '<pre dir="ltr"><code>' . implode("\n", $codeBuffer) . '</code></pre>';
            $codeBuffer = [];
            $inCodeFence = false;
        } else {
            $inCodeFence = true;
        }
    }

    public function formatDeliveryStatusHtml(string $dsnBody): string
    {
        $escaped = htmlspecialchars(trim($dsnBody), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($escaped === '') {
            return '';
        }

        return '<section class="mail-dsn-report" dir="ltr">'
            . '<strong>Delivery Status Notification (DSN)</strong>'
            . '<pre>' . $escaped . '</pre>'
            . '</section>';
    }

    /** @param array<string, string> $headers */
    public function formatEmbeddedRfc822Html(array $headers, string $innerHtml): string
    {
        $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $subject = $esc((string) ($headers['subject'] ?? '(Attached Message)'));
        $from = $esc((string) ($headers['from'] ?? ''));
        $date = $esc((string) ($headers['date'] ?? ''));

        return '<section class="mail-rfc822-embed" dir="auto">'
            . '<header><strong>Attached Message:</strong> <bdi>' . $subject . '</bdi>'
            . ($from !== '' ? ' &mdash; <bdi>' . $from . '</bdi>' : '')
            . ($date !== '' ? ' (' . $date . ')' : '')
            . '</header><div>' . $innerHtml . self::CLOSE_DIV
            . '</section>';
    }

    /** @return array{0: int, 1: string} */
    private function extractQuoteDepth(string $line): array
    {
        if (preg_match('/^((?:>\s*){1,8})(.*)$/u', $line, $m) !== 1) {
            return [0, $line];
        }

        return [substr_count($m[1], '>'), $m[2]];
    }

    private function renderMarkdownLine(string $line, bool &$inList): string
    {
        $trimmed = trim($line);
        if (preg_match('/^(#{1,6})\s+(.+)$/u', $trimmed, $hMatch) === 1) {
            $level = strlen($hMatch[1]);
            $inline = $this->formatInlineMarkdown($hMatch[2]);
            return $this->closeListIfOpen($inList) . sprintf('<h%d dir="auto">%s</h%d>', $level, $inline, $level);
        }

        if (preg_match('/^(?:[-*+]|\d+\.)\s+(.+)$/u', $trimmed, $lMatch) === 1) {
            $open = '';
            if (!$inList) {
                $inList = true;
                $open = '<ul dir="auto">';
            }
            return $open . '<li dir="auto">' . $this->formatInlineMarkdown($lMatch[1]) . '</li>';
        }

        $prefix = $this->closeListIfOpen($inList);
        $body = '';
        if ($trimmed !== '') {
            $body = str_starts_with($trimmed, '>')
                ? '<blockquote dir="auto">'
                    . $this->formatInlineMarkdown(ltrim(substr($trimmed, 1)))
                    . self::CLOSE_BLOCKQUOTE
                : '<p dir="auto">' . $this->formatInlineMarkdown($trimmed) . '</p>';
        }

        return $prefix . $body;
    }

    private function closeListIfOpen(bool &$inList): string
    {
        if (!$inList) {
            return '';
        }
        $inList = false;

        return self::CLOSE_UL;
    }

    private function formatInlineMarkdown(string $raw): string
    {
        $escaped = htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $codeTokens = [];
        $protected = (string) preg_replace_callback(
            '/`([^`]+)`/u',
            static function (array $m) use (&$codeTokens): string {
                $key = "\x02CODE" . count($codeTokens) . "\x03";
                $codeTokens[$key] = '<code>' . $m[1] . '</code>';
                return $key;
            },
            $escaped
        );
        $styled = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $protected);
        $styled = (string) preg_replace('/(?<!\*)\*([^*\s][^*]*?)\*(?!\*)/u', '<em>$1</em>', $styled);

        $withMarkdownLinks = (string) preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s"<>\)]+|mailto:[^\s"<>\)]+)\)/i',
            static fn(array $m): string => sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                $m[2],
                $m[1]
            ),
            $styled
        );

        $linked = str_contains($withMarkdownLinks, '<a ')
            ? $withMarkdownLinks
            : $this->linkifyEscapedLine($withMarkdownLinks);

        return $codeTokens !== [] ? strtr($linked, $codeTokens) : $linked;
    }

    private function linkifyEscapedLine(string $escapedLine): string
    {
        if ($escapedLine === '') {
            return '';
        }

        $withUrls = (string) preg_replace_callback(
            '/\b((?:https?:\/\/|mailto:)[^\s<>"\']+)/i',
            static function (array $m): string {
                $full = $m[1];
                $trimmedUrl = rtrim($full, '.,;:!?)');
                $suffix = substr($full, strlen($trimmedUrl));
                return sprintf(
                    '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>%s',
                    $trimmedUrl,
                    $trimmedUrl,
                    $suffix
                );
            },
            $escapedLine
        );

        return (string) preg_replace_callback(
            '/(?<![\/:"\'>a-zA-Z0-9._%+-])([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})(?![^<]*<\/a>)/',
            static fn(array $m): string => sprintf(
                '<a href="mailto:%s" target="_blank" rel="noopener noreferrer">%s</a>',
                $m[1],
                $m[1]
            ),
            $withUrls
        );
    }
}
