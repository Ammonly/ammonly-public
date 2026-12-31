<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SafeHttpHeaderBuilder;
use Psr\Http\Message\ResponseInterface;

/**
 * Shared PSR-7 `HX-Trigger` / `HX-Trigger-After-Swap` header builder for HTMX responses.
 *
 * Centralizes JSON encoding and multi-trigger header merging outside Presentation controllers
 * so HTMX controllers emit structured client events without inline `json_encode()` calls.
 *
 * @package App\Shared\Infrastructure\Http
 */
final readonly class HtmxTriggerResponder
{
    public const string HEADER_TRIGGER = 'HX-Trigger';
    public const string HEADER_TRIGGER_AFTER_SWAP = 'HX-Trigger-After-Swap';
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * Attaches or merges structured `HX-Trigger` event payloads onto a PSR-7 response.
     *
     * @param array<string, mixed> $payload Map of event name => event detail (`true`, scalar, or array).
     */
    public static function withTriggers(ResponseInterface $response, array $payload): ResponseInterface
    {
        return self::applyHeader($response, self::HEADER_TRIGGER, $payload);
    }

    /**
     * Attaches a single named `HX-Trigger` event onto a PSR-7 response.
     */
    public static function withEvent(
        ResponseInterface $response,
        string $eventName,
        mixed $detail = true,
    ): ResponseInterface {
        $trimmed = trim($eventName);
        if ($trimmed === '') {
            return $response;
        }

        return self::withTriggers($response, [$trimmed => $detail]);
    }

    /**
     * Attaches or merges structured `HX-Trigger-After-Swap` event payloads onto a PSR-7 response.
     *
     * @param array<string, mixed> $payload
     */
    public static function withAfterSwapTriggers(ResponseInterface $response, array $payload): ResponseInterface
    {
        return self::applyHeader($response, self::HEADER_TRIGGER_AFTER_SWAP, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function applyHeader(
        ResponseInterface $response,
        string $headerName,
        array $payload,
    ): ResponseInterface {
        if ($payload === []) {
            return $response;
        }
        $merged = self::mergeExistingTriggers($response->getHeaderLine($headerName), $payload);
        $encoded = json_encode($merged, self::JSON_FLAGS);

        return is_string($encoded)
            ? SafeHttpHeaderBuilder::withHxTrigger($response, $encoded, $headerName)
            : $response;
    }

    /**
     * @param array<string, mixed> $incoming
     * @return array<string, mixed>
     */
    private static function mergeExistingTriggers(string $existingHeader, array $incoming): array
    {
        $trimmed = trim($existingHeader);
        if ($trimmed === '') {
            return $incoming;
        }
        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return array_replace($decoded, $incoming);
            }
        }
        $existingMap = [];
        foreach (explode(',', $trimmed) as $token) {
            $event = trim($token);
            if ($event !== '') {
                $existingMap[$event] = true;
            }
        }

        return array_replace($existingMap, $incoming);
    }
}
