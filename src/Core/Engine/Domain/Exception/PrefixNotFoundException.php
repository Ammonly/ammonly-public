<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Exception thrown when a requested prefix record is not found in repository.
 *
 * @package App\Core\Engine\Domain\Exception
 */
final class PrefixNotFoundException extends RuntimeException
{
    /**
     * Creates exception for a missing prefix record ID.
     *
     * @param int $prefixId Missing prefix record ID.
     * @return self New exception instance.
     */
    public static function forId(int $prefixId): self
    {
        return new self(sprintf('Prefix configuration ID %d not found.', $prefixId));
    }
}
