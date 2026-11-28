<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Remote Instance API Exception.
 *
 * Thrown when HTTP communication with a remote user SaaS instance fails.
 *
 * @package App\Core\Instance\Domain\Exception
 */
final class RemoteInstanceApiException extends RuntimeException
{
    /**
     * Creates exception for HTTP error status codes.
     *
     * @param string $endpoint     Target API endpoint.
     * @param int    $statusCode   HTTP response status code.
     * @param string $responseBody Raw response body content.
     * @return self New exception instance.
     */
    public static function forHttpError(string $endpoint, int $statusCode, string $responseBody): self
    {
        $truncated = mb_substr($responseBody, 0, 250);
        return new self(
            sprintf("Remote API call to '%s' failed with HTTP %d: %s", $endpoint, $statusCode, $truncated),
            $statusCode
        );
    }

    /**
     * Creates exception for network transport or connection failures.
     *
     * @param string $endpoint     Target API endpoint.
     * @param string $errorMessage Network error description.
     * @return self New exception instance.
     */
    public static function forConnectionFailure(string $endpoint, string $errorMessage): self
    {
        return new self(
            sprintf("Failed to connect to remote instance API at '%s': %s", $endpoint, $errorMessage),
            0
        );
    }

    /**
     * Creates exception when a remote instance lacks an explicit bearer token.
     *
     * @param string $instanceName Remote instance display name.
     * @return self New exception instance.
     */
    public static function forMissingCredentials(string $instanceName): self
    {
        $label = trim($instanceName) !== '' ? trim($instanceName) : 'unnamed';

        return new self(
            sprintf("Remote instance '%s' is missing an explicit API bearer token.", $label),
            401
        );
    }
}
