<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Exception thrown when a DAV HTTP client operation fails.
 *
 * @package App\Modules\Workspace\Desk\Dav\Domain\Exception
 */
final class DavClientException extends RuntimeException
{
}
