<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Domain exception thrown during shop aftersales operations (complaints, returns).
 *
 * @package App\Modules\Shop\Customer\Domain\Exception
 */
final class ShopAftersalesException extends RuntimeException
{
}
