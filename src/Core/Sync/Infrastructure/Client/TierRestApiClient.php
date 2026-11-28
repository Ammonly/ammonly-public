<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Client\Dto\TierApiResponse;
use App\Core\Sync\Infrastructure\Security\SyncPeerHmacSigner;
use App\Shared\Http\SafeUriParser;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Nyholm\Psr7\Factory\Psr17Factory;

/**
 * Cross-Tier REST API Client.
 *
 * Dispatches authenticated REST API calls between Platform Panel and target Tiers (CRM, Helpdesk).
 * Strictly forbids direct cross-tier SQL access, routing all reads/writes via /api/v1/* endpoints.
 *
 * @package App\Core\Sync\Infrastructure\Client
 */
final class TierRestApiClient implements TierRestApiClientInterface
{
    private const string JSON_MIME = 'application/json';
    private const int TIMEOUT_SECONDS = 15;
    private readonly string $token;

    public function __construct(
        string $systemApiToken = '',
        private readonly ?string $baseUrl = null,
        private readonly ?RequestHandlerInterface $inMemoryDispatcher = null,
        private readonly ?Psr17Factory $psr17Factory = null,
        private readonly bool $allowSystemFallback = true,
        private readonly ?string $signingKey = null,
    ) {
        if ($systemApiToken !== '') {
            $this->token = $systemApiToken;
        } elseif ($this->allowSystemFallback) {
            $this->token = \App\Shared\Infrastructure\Config\ApiAuthConfigLoader::getSystemApiToken();
        } else {
            $this->token = '';
        }

        if ($this->baseUrl !== null && $this->baseUrl !== '') {
            $parsed = SafeUriParser::parse($this->baseUrl);
            $scheme = $parsed->scheme ?? '';
            $host = strtolower(trim($parsed->host ?? '', '[]'));
            if (!in_array($scheme, ['http', 'https'], true)) {
                throw new \InvalidArgumentException('TierRestApiClient: Invalid URL scheme.');
            }
            if (\App\Core\Security\Http\SsrfGuard::isCloudMetadataTarget($host)) {
                throw new \InvalidArgumentException('TierRestApiClient: SSRF blocked cloud metadata.');
            }
        }
    }

    /**
     * Executes GET request to tier REST API endpoint.
     *
     * @param string $endpoint API path (e.g. '/api/v1/engine/tickets/123').
     * @param array<string, mixed> $queryParams Optional URL query parameters.
     * @param string|null $traceId Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function get(string $endpoint, array $queryParams = [], ?string $traceId = null): TierApiResponse
    {
        return $this->request('GET', $endpoint, $queryParams, null, $traceId);
    }

    /**
     * Executes POST request to tier REST API endpoint.
     *
     * @param string $endpoint API path.
     * @param array<string, mixed> $payload Request body data.
     * @param string|null $traceId Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function post(string $endpoint, array $payload = [], ?string $traceId = null): TierApiResponse
    {
        return $this->request('POST', $endpoint, [], $payload, $traceId);
    }

    /**
     * Executes PUT request to tier REST API endpoint.
     *
     * @param string $endpoint API path.
     * @param array<string, mixed> $payload Request body data.
     * @param string|null $traceId Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function put(string $endpoint, array $payload = [], ?string $traceId = null): TierApiResponse
    {
        return $this->request('PUT', $endpoint, [], $payload, $traceId);
    }

    /**
     * Executes DELETE request to tier REST API endpoint.
     *
     * @param string $endpoint API path.
     * @param string|null $traceId Distributed tracing correlation UUID.
     * @return TierApiResponse
     */
    public function delete(string $endpoint, ?string $traceId = null): TierApiResponse
    {
        return $this->request('DELETE', $endpoint, [], null, $traceId);
    }

    /**
     * Core request dispatcher supporting both in-process PSR-15 handlers and outbound HTTP cURL.
     *
     * @param string $method
     * @param string $endpoint
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed>|null $payload
     * @param string|null $traceId
     * @return TierApiResponse
     */
    public function request(
        string $method,
        string $endpoint,
        array $queryParams = [],
        ?array $payload = null,
        ?string $traceId = null
    ): TierApiResponse {
        $effectiveTraceId = $traceId ?? bin2hex(random_bytes(16));
        $start = microtime(true);

        if (!$this->allowSystemFallback && $this->token === '') {
            return new TierApiResponse(
                statusCode: 503,
                data: ['error' => 'Sync peer bearer token is missing (fail-closed).'],
                rawBody: '{"error":"Sync peer bearer token is missing (fail-closed)."}',
                durationMs: (int) round((microtime(true) - $start) * 1000),
                errorMessage: 'Sync peer bearer token is missing (fail-closed).'
            );
        }

        if ($this->inMemoryDispatcher !== null) {
            return $this->executeInMemory($method, $endpoint, $queryParams, $payload, $effectiveTraceId, $start);
        }

        return $this->executeCurl($method, $endpoint, $queryParams, $payload, $effectiveTraceId, $start);
    }

    /**
     * Dispatches request in-memory via PSR-15 pipeline.
     */
    private function executeInMemory(
        string $method,
        string $endpoint,
        array $queryParams,
        ?array $payload,
        string $traceId,
        float $startTime
    ): TierApiResponse {
        $factory = $this->psr17Factory ?? new Psr17Factory();
        $uri = $endpoint;
        if (!empty($queryParams)) {
            $uri .= '?' . http_build_query($queryParams);
        }

        $request = $factory->createServerRequest($method, $uri)
            ->withHeader('Authorization', 'Bearer ' . $this->token)
            ->withHeader('X-Sync-Trace-Id', $traceId)
            ->withHeader('X-Sync-Origin', 'panel')
            ->withHeader('Accept', self::JSON_MIME)
            ->withQueryParams($queryParams);

        $rawJson = '';
        if ($payload !== null) {
            $rawJson = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $request->getBody()->write($rawJson);
            $request = $request->withHeader('Content-Type', self::JSON_MIME)
                ->withParsedBody($payload);
        }

        if ($this->signingKey !== null && $this->signingKey !== '') {
            $hmacHeaders = SyncPeerHmacSigner::signHeaders(
                $method,
                $uri,
                $traceId,
                $rawJson,
                $this->signingKey,
                nonce: bin2hex(random_bytes(16))
            );
            foreach ($hmacHeaders as $headerName => $headerVal) {
                $request = $request->withHeader($headerName, $headerVal);
            }
        }

        try {
            $dispatcher = $this->inMemoryDispatcher;
            /** @var ResponseInterface $response */
            $response = \App\Core\Sync\Application\Service\SyncExecutionContext::run(
                static fn(): ResponseInterface => $dispatcher->handle($request),
                $request
            );
            $raw = (string) $response->getBody();
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            $decoded = json_decode($raw, true);

            return new TierApiResponse(
                statusCode: $response->getStatusCode(),
                data: is_array($decoded) ? $decoded : [],
                rawBody: $raw,
                durationMs: $durationMs
            );
        } catch (\Exception $e) {
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            return new TierApiResponse(
                statusCode: 500,
                data: ['error' => $e->getMessage()],
                rawBody: $e->getMessage(),
                durationMs: $durationMs,
                errorMessage: $e->getMessage()
            );
        }
    }

    /**
     * Executes outbound HTTP request via cURL.
     */
    private function executeCurl(
        string $method,
        string $endpoint,
        array $queryParams,
        ?array $payload,
        string $traceId,
        float $startTime
    ): TierApiResponse {
        if ($this->baseUrl === null || trim($this->baseUrl) === '') {
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            return new TierApiResponse(
                statusCode: 503,
                data: ['error' => 'Tier REST API base URL is not configured.'],
                rawBody: '{"error":"Tier REST API base URL is not configured."}',
                durationMs: $durationMs,
                errorMessage: 'Tier REST API base URL is not configured.'
            );
        }

        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($endpoint, '/');

        if (!empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }

        $headers = [
            'Authorization: Bearer ' . $this->token,
            'X-Sync-Trace-Id: ' . $traceId,
            'X-Sync-Origin: panel',
            'Accept: ' . self::JSON_MIME,
        ];

        $ch = curl_init();
        try {
            $pinnedOptions = \App\Core\Security\Http\SsrfGuard::buildPinnedCurlOptions($url, allowPrivate: true);
        } catch (\InvalidArgumentException $e) {
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            return new TierApiResponse(
                statusCode: 403,
                data: ['error' => $e->getMessage()],
                rawBody: (string) json_encode(['error' => $e->getMessage()]),
                durationMs: $durationMs,
                errorMessage: $e->getMessage()
            );
        }

        curl_setopt_array($ch, $pinnedOptions);
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::TIMEOUT_SECONDS);
        $this->configureSslVerification($ch, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);

        $rawJson = '';
        if ($payload !== null) {
            $rawJson = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: ' . self::JSON_MIME;
            curl_setopt($ch, CURLOPT_POSTFIELDS, $rawJson);
        }

        $headers = $this->appendHmacHeaders($headers, $method, $endpoint, $queryParams, $traceId, $rawJson);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $response = curl_exec($ch);
        $durationMs = (int) round((microtime(true) - $startTime) * 1000);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        return $this->buildCurlResponse($response, $statusCode, $curlError, $durationMs);
    }

    private function configureSslVerification(\CurlHandle $ch, string $url): void
    {
        $host = strtolower(trim(SafeUriParser::extractHost($url) ?? '', '[]'));
        $isLocalHost = in_array($host, ['localhost', '127.0.0.1', '::1', 'ingress', 'app_panel'], true)
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
        $rawEnv = $_ENV['APP_ENV'] ?? ($_SERVER['APP_ENV'] ?? (getenv('APP_ENV') ?: 'prod'));
        $appEnv = strtolower(trim((string) $rawEnv));
        $verifySsl = !(in_array($appEnv, ['dev', 'test'], true) && $isLocalHost);

        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifySsl);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verifySsl ? 2 : 0);
        $clusterCaPath = dirname(__DIR__, 5) . '/storage/cluster/cluster_ca.crt';
        if ($verifySsl && is_file($clusterCaPath)) {
            curl_setopt($ch, CURLOPT_CAINFO, $clusterCaPath);
        }
    }

    /**
     * @param list<string>         $headers
     * @param array<string, mixed> $queryParams
     * @return list<string>
     */
    private function appendHmacHeaders(
        array $headers,
        string $method,
        string $endpoint,
        array $queryParams,
        string $traceId,
        string $rawJson,
    ): array {
        if ($this->signingKey === null || $this->signingKey === '') {
            return $headers;
        }

        $signedPath = $endpoint;
        if ($queryParams !== []) {
            $signedPath .= '?' . http_build_query($queryParams);
        }
        $hmacHeaders = SyncPeerHmacSigner::signHeaders(
            $method,
            $signedPath,
            $traceId,
            $rawJson,
            $this->signingKey,
            nonce: bin2hex(random_bytes(16))
        );
        foreach ($hmacHeaders as $headerName => $headerVal) {
            $headers[] = $headerName . ': ' . $headerVal;
        }

        return $headers;
    }

    private function buildCurlResponse(
        string|bool $response,
        int $statusCode,
        string $curlError,
        int $durationMs
    ): TierApiResponse {
        if ($response === false) {
            return new TierApiResponse(
                statusCode: 0,
                data: ['error' => $curlError],
                rawBody: $curlError,
                durationMs: $durationMs,
                errorMessage: $curlError
            );
        }

        $rawBody = (string) $response;
        $decoded = json_decode($rawBody, true);

        return new TierApiResponse(
            statusCode: $statusCode,
            data: is_array($decoded) ? $decoded : [],
            rawBody: $rawBody,
            durationMs: $durationMs
        );
    }
}
