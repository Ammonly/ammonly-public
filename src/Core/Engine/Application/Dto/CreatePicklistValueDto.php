<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for creating picklist values.
 *
 * Encapsulates picklist value properties with Yii3 validator attributes.
 *
 * @package App\Core\Engine\Application\Dto
 */
final class CreatePicklistValueDto extends AbstractPicklistValueDto
{
}
