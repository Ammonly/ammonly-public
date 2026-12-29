<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object representing a parsed log record with correlation metadata.
 *
 * @package App\Modules\Panel\Server\Debugging\Domain\Model
 */
final readonly class LogEntryDto
{
    /**
     * LogEntryDto constructor.
     *
     * @param string $id Unique entry identifier or Error ID.
     * @param string $timestamp Formatted ISO or standard datetime string.
     * @param string $type Error classification category.
     * @param string $requestMethod HTTP method (GET, POST, CLI, JS, SQL).
     * @param string $requestUri Request URI or CLI script path.
     * @param string $ip Client IP address.
     * @param string $user Actor identifier or 'guest'.
     * @param string $session Session token snippet or 'none'.
     * @param string $userAgent User agent header string.
     * @param string|null $errorId Reference Error ID matching production error page.
     * @param string $message Main error message.
     * @param string $file Originating file path.
     * @param int $line Originating line number.
     * @param string $trace Stack trace string.
     * @param string $sourceFile Originating log filename (e.g. php_errors.log).
     * @param int $occurrences Count of grouped consecutive or identical occurrences.
     * @param string|null $contextJson Optional pretty-printed JSON payload from structured logs.
     */
    public function __construct(
        public string $id,
        public string $timestamp,
        public string $type,
        public string $requestMethod,
        public string $requestUri,
        public string $ip,
        public string $user,
        public string $session,
        public string $userAgent,
        public ?string $errorId,
        public string $message,
        public string $file,
        public int $line,
        public string $trace,
        public string $sourceFile = LogQueryFilter::DEFAULT_FILENAME,
        public int $occurrences = 1,
        public ?string $contextJson = null
    ) {
    }

    /**
     * Returns a copy of this DTO with an updated occurrence count.
     */
    public function withOccurrences(int $count): self
    {
        return new self(
            id: $this->id,
            timestamp: $this->timestamp,
            type: $this->type,
            requestMethod: $this->requestMethod,
            requestUri: $this->requestUri,
            ip: $this->ip,
            user: $this->user,
            session: $this->session,
            userAgent: $this->userAgent,
            errorId: $this->errorId,
            message: $this->message,
            file: $this->file,
            line: $this->line,
            trace: $this->trace,
            sourceFile: $this->sourceFile,
            occurrences: max(1, $count),
            contextJson: $this->contextJson
        );
    }

    /**
     * Computes deterministic fingerprint for grouping identical consecutive errors.
     */
    public function fingerprint(): string
    {
        return hash(
            'xxh3',
            $this->sourceFile . '|' . $this->type . '|' . $this->file . ':' . $this->line . '|' . $this->message
        );
    }

    /**
     * Serializes entry into array for API responses and Twig rendering.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function toArray(): array
    {
        $hasTrace = ($this->trace !== '' && $this->trace !== 'None');
        $hasContext = ($this->contextJson !== null && $this->contextJson !== '');

        return [
            'id' => $this->id,
            'timestamp' => $this->timestamp,
            'type' => $this->type,
            'request_method' => $this->requestMethod,
            'request_uri' => $this->requestUri,
            'ip' => $this->ip,
            'user' => $this->user,
            'session' => $this->session,
            'user_agent' => $this->userAgent,
            'error_id' => $this->errorId,
            'message' => $this->message,
            'file' => $this->file,
            'short_file' => $this->resolveShortFile(),
            'line' => $this->line,
            'trace' => $this->trace,
            'has_trace' => $hasTrace,
            'source_file' => $this->sourceFile,
            'occurrences' => $this->occurrences,
            'context_json' => $this->contextJson,
            'has_context' => $hasContext,
        ];
    }

    private function resolveShortFile(): string
    {
        if ($this->file === '' || $this->file === 'unknown') {
            return '';
        }

        $clean = str_replace('\\', '/', $this->file);
        $base = basename($clean);

        return $this->line > 0 ? $base . ':' . $this->line : $base;
    }
}
