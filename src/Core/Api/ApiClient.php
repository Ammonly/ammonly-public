<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * High-Performance Internal & External REST API Client.
 */
final class ApiClient implements ApiClientInterface, ResettableCacheInterface
{
    /** @var string JSON Content-Type header value. */
    private const string JSON_MIME_TYPE = 'application/json';

    private const int MAX_REQUEST_CACHE = 64;

    /** @var array<string, string> Scoped cache of system API tokens per tier/config/settings source. */
    private static array $cachedTokens = [];

    /** @var array<string, array<string, mixed>> Request-scoped bounded query cache. */
    private array $requestCache = [];

    /**
     * ApiClient constructor.
     *
     * @param SettingsRepositoryInterface|null $settingsRepository Settings repository instance.
     * @param RequestHandlerInterface|null     $dispatcher In-memory request handler dispatcher.
     * @param Psr17Factory|null                $psr17Factory PSR-17 factory instance.
     * @param string|null                      $configPath Optional custom config path.
     */
    public function __construct(
        private ?SettingsRepositoryInterface $settingsRepository = null,
        private ?RequestHandlerInterface $dispatcher = null,
        private ?Psr17Factory $psr17Factory = null,
        private ?string $configPath = null
    ) {
        $this->psr17Factory = $psr17Factory ?? new Psr17Factory();
    }

    /**
     * Sets internal request dispatcher for in-process direct API execution.
     *
     * @param RequestHandlerInterface $dispatcher Internal dispatcher instance.
     */
    public function setDispatcher(RequestHandlerInterface $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * Retrieves Bearer API token with priority: config file -> settings repo.
     *
     * @return string System Bearer token.
     */
    public function getToken(): string
    {
        $scopeKey = ($this->configPath ?? 'default') . ':'
            . ($this->settingsRepository !== null ? spl_object_id($this->settingsRepository) : 'norepo')
            . ':' . (new TierPrefixResolver())->resolvePrefix();
        if (isset(self::$cachedTokens[$scopeKey])) {
            return self::$cachedTokens[$scopeKey];
        }

        $configToken = $this->loadTokenFromConfig();
        if ($configToken !== null) {
            BoundedLruMap::put(self::$cachedTokens, $scopeKey, $configToken, 16, self::class);
            return $configToken;
        }

        $resolved = $this->settingsRepository !== null
            ? $this->settingsRepository->get('system_api_token', '')
            : '';
        BoundedLruMap::put(self::$cachedTokens, $scopeKey, $resolved, 16, self::class);

        return $resolved;
    }

    /** Loads system API token from config/settings/api.php if present. */
    private function loadTokenFromConfig(): ?string
    {
        if ($this->configPath !== null) {
            if (!file_exists($this->configPath)) {
                return null;
            }
            $config = (static fn(string $file): mixed => include $file)($this->configPath);
            return (is_array($config) && !empty($config['system_api_token']))
                ? (string) $config['system_api_token']
                : null;
        }

        $token = \App\Shared\Infrastructure\Config\ApiAuthConfigLoader::getSystemApiToken();
        return $token !== '' ? $token : null;
    }

    public static function resetTokenCache(): void
    {
        self::$cachedTokens = [];
    }

    public static function resetMemoryState(): void
    {
        self::$cachedTokens = [];
    }

    public function clearRequestCache(): void
    {
        $this->requestCache = [];
    }

    /** {@inheritdoc} */
    public function get(string $path, array $queryParams = [], bool $useCache = true): array
    {
        $cacheKey = $path . '?' . http_build_query($queryParams);
        if ($useCache && BoundedLruMap::has($this->requestCache, $cacheKey)) {
            /** @var array<string, mixed> */
            return BoundedLruMap::get($this->requestCache, $cacheKey);
        }

        $request = $this->createRequest('GET', $path, $queryParams);
        $response = $this->send($request);
        $data = $this->decodeResponse($response);

        if ($useCache && $response->getStatusCode() === 200) {
            BoundedLruMap::put($this->requestCache, $cacheKey, $data, self::MAX_REQUEST_CACHE);
        }

        return $data;
    }

    /**
     * {@inheritdoc}
     */
    public function post(string $path, array $body = []): array
    {
        $request = $this->createRequest('POST', $path, [], $body);
        $response = $this->send($request);
        return $this->decodeResponse($response);
    }

    /**
     * {@inheritdoc}
     */
    public function put(string $path, array $body = []): array
    {
        $request = $this->createRequest('PUT', $path, [], $body);
        $response = $this->send($request);
        return $this->decodeResponse($response);
    }

    /**
     * {@inheritdoc}
     */
    public function delete(string $path, array $body = []): array
    {
        $request = $this->createRequest('DELETE', $path, [], $body);
        $response = $this->send($request);
        return $this->decodeResponse($response);
    }

    /**
     * {@inheritdoc}
     */
    public function send(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher->handle($request);
        }

        $factory = $this->psr17Factory ?? new Psr17Factory();
        $response = $factory->createResponse(500);
        $response->getBody()->write((string)json_encode([
            'status' => false,
            'error'  => 'No API dispatcher configured.',
        ]));
        return $response->withHeader('Content-Type', self::JSON_MIME_TYPE);
    }

    /**
     * Creates authenticated PSR-7 ServerRequest for API path.
     *
     * @param string $method HTTP method.
     * @param string $path Endpoint path.
     * @param array<string, mixed> $queryParams Query parameters.
     * @param array<string, mixed>|null $body Payload body.
     * @return ServerRequestInterface Built PSR-7 request.
     */
    private function createRequest(
        string $method,
        string $path,
        array $queryParams = [],
        ?array $body = null
    ): ServerRequestInterface {
        $factory = $this->psr17Factory ?? new Psr17Factory();
        $uri = $path;
        if (!empty($queryParams)) {
            $uri .= '?' . http_build_query($queryParams);
        }

        $token = $this->getToken();
        $request = $factory->createServerRequest($method, $uri)
            ->withHeader('Authorization', 'Bearer ' . $token)
            ->withHeader('Accept', self::JSON_MIME_TYPE)
            ->withQueryParams($queryParams);

        if ($body !== null) {
            $json = (string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $request->getBody()->write($json);
            $request = $request->withHeader('Content-Type', self::JSON_MIME_TYPE)
                ->withParsedBody($body);
        }

        return $request;
    }

    /**
     * Decodes PSR-7 response body to array.
     *
     * @param ResponseInterface $response PSR-7 Response.
     * @return array<string, mixed> Decoded array.
     */
    private function decodeResponse(ResponseInterface $response): array
    {
        $body = (string)$response->getBody();
        if ($body === '') {
            return [];
        }

        /** @var mixed $data */
        $data = json_decode($body, true);
        return is_array($data) ? $data : ['raw' => $body];
    }
}
