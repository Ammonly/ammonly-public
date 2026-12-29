<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\Debugging\Domain\Model\LogEntryDto;
use App\Modules\Panel\Server\Debugging\Domain\Model\LogQueryFilter;
use App\Shared\Http\SafeUriParser;

/**
 * Multi-format log entry parser supporting PHP exceptions, JS/client errors, and structured single-line logs.
 *
 * @package App\Modules\Panel\Server\Debugging\Application\Service
 */
final class LogEntryParser
{
    /**
     * Parses a raw log block or line into a structured LogEntryDto.
     */
    public function parse(string $raw, string $sourceFile = LogQueryFilter::DEFAULT_FILENAME): LogEntryDto
    {
        $trimmed = trim($raw);
        $lines = preg_split("/\r\n|\n|\r/", $trimmed) ?: [$trimmed];

        if (count($lines) === 1 && !str_starts_with($lines[0], 'Message:')) {
            $singleLineDto = $this->tryParseSingleLine($lines[0], $sourceFile);
            if ($singleLineDto !== null) {
                return $singleLineDto;
            }
        }

        return $this->parseMultiLineBlock($lines, $sourceFile);
    }

    /**
     * Collapses consecutive identical log entries (without distinct Error IDs) into occurrence counts.
     *
     * @param list<LogEntryDto> $entries Parsed log entries.
     * @return list<LogEntryDto> Deduplicated entries with occurrence counters.
     */
    public function collapseConsecutiveDuplicates(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            $lastIdx = count($result) - 1;
            if ($lastIdx >= 0 && $result[$lastIdx]->fingerprint() === $entry->fingerprint()) {
                $result[$lastIdx] = $result[$lastIdx]->withOccurrences($result[$lastIdx]->occurrences + 1);
                continue;
            }
            $result[] = $entry;
        }

        return $result;
    }

    private function tryParseSingleLine(string $line, string $sourceFile): ?LogEntryDto
    {
        if (!preg_match('/^\[(\d{4}-\d{2}-\d{2}\s+[\d:.]+)\]\s+\[([^\]]+)\]\s+(.*)$/', $line, $m)) {
            return null;
        }

        $timestamp = trim($m[1]);
        $type = trim($m[2]);
        $rest = trim($m[3]);
        if (preg_match('/^\[(\w+)\s+([^\]]+)\]/', $rest)) {
            return null;
        }

        $message = $rest;
        $file = 'unknown';
        $uri = $sourceFile;
        $contextJson = null;

        if (preg_match('/^(.*?)\s*(\{.*\})$/', $rest, $jm)) {
            $candidateMsg = trim($jm[1]);
            $decoded = json_decode($jm[2], true);
            if (is_array($decoded)) {
                $message = $candidateMsg !== '' ? $candidateMsg : $rest;
                $contextJson = (string) json_encode(
                    $decoded,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                if (isset($decoded['source']) && is_string($decoded['source']) && $decoded['source'] !== '') {
                    $file = $decoded['source'];
                    $uri = basename(str_replace('\\', '/', $file));
                }
            }
        }

        $id = substr(hash('sha256', $line . $sourceFile), 0, 12);

        return new LogEntryDto(
            id: $id,
            timestamp: $timestamp,
            type: $type !== '' ? $type : 'INFO',
            requestMethod: $type !== '' ? $type : 'LOG',
            requestUri: $uri,
            ip: '127.0.0.1',
            user: 'system',
            session: 'none',
            userAgent: 'CLI',
            errorId: null,
            message: $message,
            file: $file,
            line: 0,
            trace: '',
            sourceFile: $sourceFile,
            occurrences: 1,
            contextJson: $contextJson
        );
    }

    /**
     * @param list<string> $lines
     */
    private function parseMultiLineBlock(array $lines, string $sourceFile): LogEntryDto
    {
        $header = $lines[0] ?? '';
        $headerMeta = $this->parseHeaderMetadata($header);
        $bodyMeta = $this->parseBodyLines(array_slice($lines, 1), $headerMeta['uri'], $headerMeta['method']);

        $message = $bodyMeta['message'] !== '' ? $bodyMeta['message'] : $header;
        $id = $headerMeta['errorId'] ?? substr(hash('sha256', $header . $message . $sourceFile), 0, 12);

        return new LogEntryDto(
            id: $id,
            timestamp: $headerMeta['timestamp'],
            type: $headerMeta['type'],
            requestMethod: $bodyMeta['method'],
            requestUri: $bodyMeta['uri'],
            ip: $headerMeta['ip'],
            user: $headerMeta['user'],
            session: $headerMeta['session'],
            userAgent: $headerMeta['ua'],
            errorId: $headerMeta['errorId'],
            message: $message,
            file: $bodyMeta['file'],
            line: $bodyMeta['line'],
            trace: $bodyMeta['trace'],
            sourceFile: $sourceFile
        );
    }

    /**
     * @return array{
     *     timestamp: string,
     *     type: string,
     *     method: string,
     *     uri: string,
     *     ip: string,
     *     user: string,
     *     session: string,
     *     ua: string,
     *     errorId: ?string
     * }
     */
    private function parseHeaderMetadata(string $header): array
    {
        $timestamp = date('Y-m-d H:i:s');
        $type = 'UNKNOWN';
        $method = 'CLI';
        $uri = '/';

        if (preg_match('/^\[(.*?)\]\s+\[(.*?)\]\s+\[(\w+)\s+(.*?)\]/', $header, $m)) {
            $timestamp = trim($m[1]);
            $type = trim($m[2]);
            $method = trim($m[3]);
            $uri = trim($m[4]);
        } elseif (preg_match('/^\[(\d{4}-\d{2}-\d{2}\s+[\d:.]+)\]\s+\[([^\]]+)\]/', $header, $m)) {
            $timestamp = trim($m[1]);
            $type = trim($m[2]);
            $method = str_contains($type, 'JS') ? 'JS' : 'CLIENT';
        }

        return [
            'timestamp' => $timestamp,
            'type' => $type,
            'method' => $method,
            'uri' => $uri,
            'ip' => $this->extractBracketTag($header, 'IP') ?? '127.0.0.1',
            'user' => $this->extractBracketTag($header, 'User') ?? 'guest',
            'session' => $this->extractBracketTag($header, 'Session') ?? 'none',
            'ua' => $this->extractBracketTag($header, 'UA') ?? 'N/A',
            'errorId' => $this->extractBracketTag($header, 'Error-ID'),
        ];
    }

    private function extractBracketTag(string $header, string $tag): ?string
    {
        $pattern = '/\[' . preg_quote($tag, '/') . ':\s*(.*?)\]/';
        return preg_match($pattern, $header, $m) ? trim($m[1]) : null;
    }

    /**
     * @param list<string> $bodyLines
     * @return array{message: string, file: string, line: int, trace: string, uri: string, method: string}
     */
    private function parseBodyLines(array $bodyLines, string $defaultUri, string $defaultMethod): array
    {
        $state = [
            'message' => '',
            'file' => 'unknown',
            'line' => 0,
            'trace' => '',
            'uri' => $defaultUri,
            'method' => $defaultMethod,
            'inTrace' => false,
        ];

        foreach ($bodyLines as $bodyLine) {
            $this->consumeBodyLine($bodyLine, $state);
        }

        return [
            'message' => $state['message'],
            'file' => $state['file'],
            'line' => $state['line'],
            'trace' => trim($state['trace']),
            'uri' => $state['uri'],
            'method' => $state['method'],
        ];
    }

    /**
     * @param array{
     *     message: string,
     *     file: string,
     *     line: int,
     *     trace: string,
     *     uri: string,
     *     method: string,
     *     inTrace: bool
     * } $state
     */
    private function consumeBodyLine(string $bodyLine, array &$state): void
    {
        if ($state['inTrace']) {
            $state['trace'] .= ($state['trace'] === '' ? '' : "\n") . $bodyLine;
        } elseif (str_starts_with($bodyLine, 'Message: ')) {
            $state['message'] = substr($bodyLine, 9);
        } elseif (!$this->tryConsumeLocationLine($bodyLine, $state)) {
            $this->consumeFallbackBodyLine($bodyLine, $state);
        }
    }

    /**
     * @param array{
     *     message: string,
     *     file: string,
     *     line: int,
     *     trace: string,
     *     uri: string,
     *     method: string,
     *     inTrace: bool
     * } $state
     */
    private function consumeFallbackBodyLine(string $bodyLine, array &$state): void
    {
        if (str_starts_with($bodyLine, 'Trace:') || str_starts_with($bodyLine, 'Stack:')) {
            $state['inTrace'] = true;
        } elseif ($state['message'] === '') {
            $state['message'] = $bodyLine;
        }
    }

    /**
     * @param array{
     *     message: string,
     *     file: string,
     *     line: int,
     *     trace: string,
     *     uri: string,
     *     method: string,
     *     inTrace: bool
     * } $state
     */
    private function tryConsumeLocationLine(string $bodyLine, array &$state): bool
    {
        if (preg_match('/^File:\s*(.*?):(\d+)$/', $bodyLine, $m) === 1) {
            $state['file'] = trim($m[1]);
            $state['line'] = (int) $m[2];
            return true;
        }
        if (preg_match('/^URL:\s*(.*?)\s*\(Line:\s*(\d+),\s*Col:\s*\d+\)$/', $bodyLine, $m) === 1) {
            $uri = $this->resolveUrlLineUri(trim($m[1]));
            $state['uri'] = $uri;
            $state['file'] = $uri;
            $state['line'] = (int) $m[2];
            return true;
        }

        return false;
    }

    private function resolveUrlLineUri(string $rawUrl): string
    {
        $parsedUrl = SafeUriParser::parse($rawUrl);
        $parsedPath = $parsedUrl?->path;
        if ($parsedPath === null || $parsedPath === '') {
            return $rawUrl;
        }
        $parsedQuery = $parsedUrl?->query;
        if ($parsedQuery !== null && $parsedQuery !== '') {
            return $parsedPath . '?' . $parsedQuery;
        }

        return $parsedPath;
    }
}
