<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Backward compatibility contract for customer repository operations.
 */
interface ModeratorRepositoryInterface extends CustomerRepositoryInterface
{
}
