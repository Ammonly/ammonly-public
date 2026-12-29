<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Base domain exception for webmail operations.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Exception
 */
class WebmailException extends RuntimeException
{
}
