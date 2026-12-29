<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Driver;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Pdf\Contract\PdfRendererDriverInterface as CorePdfRendererDriverInterface;

/**
 * PDF Rendering Engine Driver Contract.
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Driver
 */
interface PdfRendererDriverInterface extends CorePdfRendererDriverInterface
{
}
