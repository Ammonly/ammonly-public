<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;

/**
 * Domain exception for Data Exchange operations (Import and Export).
 *
 * @package App\Core\DataExchange\Domain\Exception
 */
final class DataExchangeException extends Exception
{
}
