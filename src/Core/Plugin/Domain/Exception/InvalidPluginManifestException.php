<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DomainException;

/**
 * Thrown when a `Config/plugin.php` or `Config/plugin.extend.php` manifest violates structural invariants.
 */
final class InvalidPluginManifestException extends DomainException
{
    public static function forSource(string $source, string $reason): self
    {
        return new self(sprintf('Invalid plugin manifest [%s]: %s', $source, $reason));
    }
}
