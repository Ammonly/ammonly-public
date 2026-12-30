<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Domain exception thrown during shop aftersales operations (complaints, returns).
 *
 * @package App\Core\Portal\Account\Domain\Exception
 */
final class CmsAftersalesException extends RuntimeException
{
}
