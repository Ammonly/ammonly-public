<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Record Not Found Domain Exception.
 *
 * Thrown when the engine cannot locate a record by the given ID
 * in the module target table.
 *
 * @package App\Core\Engine\Domain\Exception
 */
final class RecordNotFoundException extends RuntimeException
{
    /**
     * Creates a RecordNotFoundException for a given module and record ID.
     *
     * @param string $moduleName The module where the record was searched.
     * @param int    $recordId   The ID that could not be found.
     * @return self Configured exception instance.
     */
    public static function forId(string $moduleName, int $recordId): self
    {
        return new self(
            sprintf('Record #%d not found in module "%s".', $recordId, $moduleName)
        );
    }
}
