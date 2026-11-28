<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Client Contract.
 *
 * Defines standard interface for internal and external REST API consumers.
 *
 * @package App\Core\Api
 */
interface ApiClientInterface
{
    /**
     * Executes GET request to REST API endpoint with optional memoization cache.
     *
     * @param string $path API endpoint path (e.g. '/api/v1/translations/app').
     * @param array<string, mixed> $queryParams Query string parameters.
     * @param bool $useCache Whether to cache response payload.
     * @return array<string, mixed> Decoded JSON payload array.
     */
    public function get(string $path, array $queryParams = [], bool $useCache = true): array;

    /**
     * Executes POST request to REST API endpoint.
     *
     * @param string $path API endpoint path.
     * @param array<string, mixed> $body JSON payload data.
     * @return array<string, mixed> Decoded JSON response array.
     */
    public function post(string $path, array $body = []): array;

    /**
     * Executes PUT request to REST API endpoint.
     *
     * @param string $path API endpoint path.
     * @param array<string, mixed> $body JSON payload data.
     * @return array<string, mixed> Decoded JSON response array.
     */
    public function put(string $path, array $body = []): array;

    /**
     * Executes DELETE request to REST API endpoint.
     *
     * @param string $path API endpoint path.
     * @param array<string, mixed> $body Optional JSON payload data.
     * @return array<string, mixed> Decoded JSON response array.
     */
    public function delete(string $path, array $body = []): array;

    /**
     * Sends raw PSR-7 request through client pipeline.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return ResponseInterface PSR-7 response.
     */
    public function send(ServerRequestInterface $request): ResponseInterface;
}
