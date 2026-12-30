<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Checkout\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Domain exception thrown during shop checkout operations.
 *
 * @package App\Core\Commerce\Checkout\Domain\Exception
 */
final class CmsCheckoutException extends RuntimeException
{
}
