<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalized immutable response object returned by TierApiClientInterface.
 *
 * @package App\Core\Api\Client
 */
final readonly class TierApiResponse
{
    /**
     * TierApiResponse constructor.
     *
     * @param int                  $statusCode HTTP status code.
     * @param array<string, mixed> $data       Parsed JSON data payload.
     * @param array<string, mixed> $meta       Metadata (pagination, counts).
     * @param string|null          $error      Normalized error message if failed.
     * @param string               $rawBody    Raw response body content.
     */
    public function __construct(
        public int $statusCode,
        public array $data = [],
        public array $meta = [],
        public ?string $error = null,
        public string $rawBody = ''
    ) {
    }

    /**
     * Determines whether the HTTP request was successful (2xx).
     *
     * @return bool True if 200 <= status < 300.
     */
    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * Factory creating successful response.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $meta
     * @param int                  $statusCode
     * @return self
     */
    public static function success(array $data, array $meta = [], int $statusCode = 200): self
    {
        return new self($statusCode, $data, $meta, null);
    }

    /**
     * Factory creating failure response.
     *
     * @param string $error
     * @param int    $statusCode
     * @param string $rawBody
     * @return self
     */
    public static function failure(string $error, int $statusCode = 400, string $rawBody = ''): self
    {
        return new self($statusCode, [], [], $error, $rawBody);
    }
}
