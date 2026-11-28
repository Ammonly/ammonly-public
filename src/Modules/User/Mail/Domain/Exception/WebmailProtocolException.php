<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Exception thrown during mail protocol communication errors (IMAP, Exchange, JMAP).
 *
 * @package App\Modules\Mail\Domain\Exception
 */
final class WebmailProtocolException extends WebmailException
{
}
