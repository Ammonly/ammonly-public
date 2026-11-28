<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Domain Exception thrown when a Customer entity cannot be located.
 */
final class CustomerNotFoundException extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Customer with ID %d was not found.', $id));
    }

    public static function forIdentifier(string $identifier): self
    {
        return new self(sprintf('Customer with identifier "%s" was not found.', $identifier));
    }
}

if (!class_exists('App\Modules\Tenant\Moderators\Domain\Exception\ModeratorNotFoundException', false)) {
    class_alias(
        CustomerNotFoundException::class,
        'App\Modules\Tenant\Moderators\Domain\Exception\ModeratorNotFoundException'
    );
}
