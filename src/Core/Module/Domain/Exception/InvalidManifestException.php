<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Exception thrown when a module manifest has invalid structure or missing mandatory attributes.
 */
final class InvalidManifestException extends InvalidArgumentException
{
    public function __construct(string $manifestPath, string $reason)
    {
        parent::__construct(
            sprintf("Invalid module manifest at '%s': %s", $manifestPath, $reason)
        );
    }
}
