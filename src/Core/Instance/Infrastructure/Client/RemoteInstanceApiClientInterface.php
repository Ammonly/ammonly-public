<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Instance\Domain\Model\UserInstance;

/**
 * Remote Instance API Client Interface.
 *
 * Defines HTTP communication contract with remote SaaS application instances.
 *
 * @package App\Core\Instance\Infrastructure\Client
 */
interface RemoteInstanceApiClientInterface
{
    /**
     * Executes GET request to remote instance API endpoint.
     *
     * @param UserInstance       $instance    Target user instance.
     * @param string               $endpoint    Relative API endpoint (e.g. '/engine/system_users/list').
     * @param array<string, mixed> $queryParams Optional URL query parameters.
     * @return array<string, mixed> Decoded JSON response.
     */
    public function get(UserInstance $instance, string $endpoint, array $queryParams = []): array;

    /**
     * Executes POST request to remote instance API endpoint.
     *
     * @param UserInstance       $instance Target user instance.
     * @param string               $endpoint Relative API endpoint.
     * @param array<string, mixed> $payload  Request body data.
     * @return array<string, mixed> Decoded JSON response.
     */
    public function post(UserInstance $instance, string $endpoint, array $payload = []): array;

    /**
     * Executes PUT request to remote instance API endpoint.
     *
     * @param UserInstance       $instance Target user instance.
     * @param string               $endpoint Relative API endpoint.
     * @param array<string, mixed> $payload  Request body data.
     * @return array<string, mixed> Decoded JSON response.
     */
    public function put(UserInstance $instance, string $endpoint, array $payload = []): array;

    /**
     * Executes DELETE request to remote instance API endpoint.
     *
     * @param UserInstance $instance Target user instance.
     * @param string         $endpoint Relative API endpoint.
     * @return array<string, mixed> Decoded JSON response.
     */
    public function delete(UserInstance $instance, string $endpoint): array;
}
