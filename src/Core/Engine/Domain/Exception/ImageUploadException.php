<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Dedicated exception thrown when an image upload, storage or processing operation fails.
 */
final class ImageUploadException extends RuntimeException
{
}
