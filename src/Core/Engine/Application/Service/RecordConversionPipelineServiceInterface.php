<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\ConversionRequestDto;
use App\Core\Engine\Application\Dto\ConversionResultDto;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Contract for the unified CRM sales record conversion pipeline.
 */
interface RecordConversionPipelineServiceInterface
{
    public function convert(ConversionRequestDto $request, PermissionContext $context): ConversionResultDto;
}
