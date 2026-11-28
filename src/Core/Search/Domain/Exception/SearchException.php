<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Search Domain Exception.
 *
 * Thrown when search validation, parsing, or execution constraints are violated.
 *
 * @package App\Core\Search\Domain\Exception
 */
final class SearchException extends RuntimeException
{
    /**
     * Creates an exception for an invalid search mode.
     *
     * @param string $mode Unknown mode string.
     * @return self New instance.
     */
    public static function invalidMode(string $mode): self
    {
        return new self(sprintf('Invalid search mode "%s".', $mode));
    }

    /**
     * Creates an exception for an unpermitted module search.
     *
     * @param string $moduleName Module name.
     * @return self New instance.
     */
    public static function accessDenied(string $moduleName): self
    {
        return new self(sprintf('Access denied for module "%s".', $moduleName));
    }

    /**
     * Creates an exception for an unexpected search query execution failure.
     *
     * @param string          $moduleName Target module name.
     * @param \Throwable|null $previous   Underlying database exception.
     * @return self New instance.
     */
    public static function queryFailed(string $moduleName, ?\Throwable $previous = null): self
    {
        return new self(sprintf('Search query failed for module "%s".', $moduleName), 500, $previous);
    }
}
