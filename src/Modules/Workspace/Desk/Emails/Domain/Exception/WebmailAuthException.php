<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Exception thrown when webmail authentication or account resolution fails.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Exception
 */
final class WebmailAuthException extends WebmailException
{
}
