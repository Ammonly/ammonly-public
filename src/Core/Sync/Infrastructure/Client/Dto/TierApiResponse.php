<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier REST API Response DTO.
 *
 * Encapsulates status code, parsed JSON payload, latency, and error diagnostics.
 *
 * @package App\Core\Sync\Infrastructure\Client\Dto
 */
final readonly class TierApiResponse
{
    /**
     * @param int                  $statusCode   HTTP response status code.
     * @param array<string, mixed> $data         Decoded JSON response data.
     * @param string               $rawBody      Raw response string.
     * @param int                  $durationMs   Round-trip execution duration in milliseconds.
     * @param string|null          $errorMessage Optional failure reason.
     */
    public function __construct(
        public int $statusCode,
        public array $data,
        public string $rawBody,
        public int $durationMs = 0,
        public ?string $errorMessage = null,
    ) {
    }

    /**
     * Determines whether HTTP status code represents successful 2xx outcome.
     */
    public function isSuccess(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * Extracts record ID from response payload.
     */
    public function extractRecordId(): ?int
    {
        $id = $this->data['id'] ?? $this->data['data']['id'] ?? null;
        return is_numeric($id) ? (int) $id : null;
    }
}
