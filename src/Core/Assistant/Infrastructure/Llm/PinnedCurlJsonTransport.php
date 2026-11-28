<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Infrastructure\Llm;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Security\Http\SsrfGuard;
use Closure;
use InvalidArgumentException;

/**
 * Outbound DNS-pinned HTTP/JSON client for LLM REST APIs with zero credential leakage and Docker hints.
 *
 * @package App\Core\Assistant\Infrastructure\Llm
 */
final readonly class PinnedCurlJsonTransport
{
    /**
     * @param Closure|null $dnsResolver   Optional `fn(string $host): list<string>` for deterministic SSRF tests.
     * @param Closure|null $httpTransport Optional HTTP transport callback for deterministic unit tests.
     */
    public function __construct(
        private ?Closure $dnsResolver = null,
        private ?Closure $httpTransport = null,
    ) {
    }

    /**
     * Executes a DNS-pinned JSON HTTP request and decodes the response payload.
     *
     * @param array<string, string>     $headers
     * @param array<string, mixed>|null $payload
     * @return array{status: int, decoded: array<string, mixed>|null, raw: string, duration_ms: int}
     */
    public function requestJson(
        string $method,
        string $url,
        array $headers,
        ?array $payload,
        bool $allowPrivateNetwork,
        int $connectTimeoutSeconds,
        int $requestTimeoutSeconds,
    ): array {
        try {
            $pinnedOptions = SsrfGuard::buildPinnedCurlOptions($url, $allowPrivateNetwork, $this->dnsResolver);
        } catch (InvalidArgumentException $e) {
            $hint = !$allowPrivateNetwork && $this->looksLikeLocalAddress($url)
                ? ' Enable "Allow Private LAN / Localhost" on the AI Integration to connect to local LLM servers.'
                : '';
            throw AiCopilotException::ssrfBlocked($e->getMessage() . $hint);
        }

        $encodedBody = $payload !== null
            ? (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;

        $startNs = hrtime(true);
        if ($this->httpTransport !== null) {
            /** @var array{status: int, body: string} $mockResp */
            $mockResp = ($this->httpTransport)($method, $url, $headers, $encodedBody, $pinnedOptions);
            $status = (int) $mockResp['status'];
            $rawBody = (string) $mockResp['body'];
        } else {
            [$status, $rawBody] = $this->executeCurl(
                $method,
                $url,
                $headers,
                $encodedBody,
                $pinnedOptions,
                $connectTimeoutSeconds,
                $requestTimeoutSeconds
            );
        }

        $durationMs = (int) max(0, round((hrtime(true) - $startNs) / 1_000_000.0));
        $decoded = json_decode($rawBody, true);

        return [
            'status'      => $status,
            'decoded'     => is_array($decoded) ? $decoded : null,
            'raw'         => $rawBody,
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * Strips internal `<think>...</think>` reasoning blocks emitted by local reasoning models.
     */
    public static function stripThinkingBlocks(string $rawText): string
    {
        $withoutClosed = (string) preg_replace('/<think\b[^>]*>.*?<\/think>/is', '', $rawText);
        $withoutUnclosed = (string) preg_replace('/<think\b[^>]*>.*$/is', '', $withoutClosed);

        return trim($withoutUnclosed);
    }

    /**
     * Extracts a structured JSON object even when wrapped in markdown fences or `<think>` blocks.
     *
     * @return array<string, mixed>|null
     */
    public static function extractJsonObject(string $rawText): ?array
    {
        $trimmed = self::stripThinkingBlocks($rawText);
        if ($trimmed === '') {
            return null;
        }
        $candidate = $trimmed;
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $trimmed, $m) === 1) {
            $candidate = $m[1];
        } else {
            $firstBrace = strpos($trimmed, '{');
            $lastBrace = strrpos($trimmed, '}');
            if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
                $candidate = substr($trimmed, $firstBrace, $lastBrace - $firstBrace + 1);
            }
        }
        $decoded = json_decode($candidate, true);
        if (!is_array($decoded)) {
            return null;
        }
        unset($decoded['thought'], $decoded['reasoning']);

        return $decoded;
    }

    /**
     * Detects whether `$rawText` is an incomplete/truncated JSON protocol envelope (e.g. `{"thought": "...`)
     * that must NEVER be displayed as plain assistant markdown in the chat bubble.
     */
    public static function looksLikeTruncatedOrMalformedJsonEnvelope(string $rawText): bool
    {
        $clean = self::stripThinkingBlocks($rawText);
        if ($clean === '') {
            return true;
        }
        if (self::extractJsonObject($clean) !== null) {
            return false;
        }
        $unwrapped = (string) preg_replace('/^```(?:json)?\s*/i', '', $clean);

        return str_starts_with(ltrim($unwrapped), '{')
            || preg_match('/"(?:intent|thought|reasoning|queries|query|assistant_message)"\s*:/i', $unwrapped) === 1;
    }

    /**
     * @param array<string, string> $headers
     * @param array<int, mixed>     $pinnedOptions
     * @return array{0: int, 1: string}
     */
    private function executeCurl(
        string $method,
        string $url,
        array $headers,
        ?string $encodedBody,
        array $pinnedOptions,
        int $connectTimeoutSeconds,
        int $requestTimeoutSeconds,
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            throw AiCopilotException::upstreamFailed('Failed to initialize outbound cURL handle.');
        }

        $headerLines = ['Accept: application/json'];
        foreach ($headers as $name => $val) {
            $cleanName = str_replace(["\r", "\n"], '', $name);
            $cleanVal = str_replace(["\r", "\n"], '', $val);
            $headerLines[] = "{$cleanName}: {$cleanVal}";
        }
        if ($encodedBody !== null) {
            $headerLines[] = 'Content-Type: application/json; charset=utf-8';
        }

        curl_setopt_array($ch, $pinnedOptions + [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeoutSeconds),
            CURLOPT_TIMEOUT        => max(2, $requestTimeoutSeconds),
            CURLOPT_MAXFILESIZE    => 4 * 1024 * 1024,
        ]);
        if ($encodedBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encodedBody);
        }

        $raw = curl_exec($ch);
        $errNo = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false || $errNo !== 0) {
            throw AiCopilotException::upstreamFailed($this->formatTransportError($errNo, $url));
        }

        return [$status, (string) $raw];
    }

    private function formatTransportError(int $curlErrNo, string $url): string
    {
        if ($curlErrNo === CURLE_OPERATION_TIMEDOUT) {
            return 'AI model endpoint timed out before completing the response.';
        }
        if ($curlErrNo === CURLE_COULDNT_CONNECT && $this->looksLikeLoopback($url)) {
            return 'Connection refused on loopback address. If Ammonly runs inside Docker or WSL while LM Studio '
                . 'or Ollama runs on the host machine, configure host.docker.internal (or LAN IP) instead of '
                . '127.0.0.1 and enable "Allow Private LAN / Localhost".';
        }

        return sprintf('Outbound LLM transport failed (cURL error code %d).', $curlErrNo);
    }

    private function looksLikeLoopback(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    }

    private function looksLikeLocalAddress(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $this->looksLikeLoopback($url)
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || str_starts_with($host, '192.168.')
            || str_starts_with($host, '10.');
    }
}
