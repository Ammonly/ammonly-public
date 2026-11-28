<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Importer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Domain/Application exception raised when a template `.zip` package fails security,
 * XML/JSON manifest, external-URL, or Twig compilation checks.
 */
final class TemplatePackageImportException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message, $httpStatus);
    }
}
