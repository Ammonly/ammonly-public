<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for HTTP client with SSRF protection.
 *
 * @package App\Modules\Panel\Automation\Integrations\Infrastructure\Security
 */
interface SsrfProtectionClientInterface
{
    /**
     * Executes GET request with SSRF validation.
     *
     * @param string                $url     Target URL.
     * @param array<string, string> $headers Request headers.
     * @param int                   $timeout Max timeout in seconds.
     * @return array{status: int, body: string}
     */
    public function get(string $url, array $headers = [], int $timeout = 3): array;

    /**
     * Executes POST request with SSRF validation.
     *
     * @param string                $url     Target URL.
     * @param array<string, string> $headers Request headers.
     * @param string|null           $body    Request payload.
     * @param int                   $timeout Max timeout in seconds.
     * @return array{status: int, body: string}
     */
    public function post(string $url, array $headers = [], ?string $body = null, int $timeout = 3): array;

    /**
     * Executes an outbound HTTP request with SSRF validation and strict timeout limits.
     *
     * @param string                $url     Target API endpoint.
     * @param string                $method  HTTP method ('GET', 'POST', etc.).
     * @param array<string, string> $headers Request headers.
     * @param string|null           $body    Optional JSON or form payload.
     * @param int                   $timeout Max request timeout in seconds.
     * @return array{status: int, body: string} HTTP response status code and body.
     */
    public function request(
        string $url,
        string $method = 'GET',
        array $headers = [],
        ?string $body = null,
        int $timeout = 3
    ): array;
}
