<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Domain exception thrown upon cart business logic or item availability violations.
 *
 * @package App\Modules\Cms\Ecommerce\Cart\Domain\Exception
 */
final class CmsCartException extends RuntimeException
{
}
