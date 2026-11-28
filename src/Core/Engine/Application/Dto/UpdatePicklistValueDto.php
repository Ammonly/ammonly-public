<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Validator\Rule\In;

/**
 * Data Transfer Object for updating picklist values.
 *
 * Encapsulates modified picklist value fields with Yii3 validator attributes.
 *
 * @package App\Core\Engine\Application\Dto
 */
final class UpdatePicklistValueDto extends AbstractPicklistValueDto
{
    #[Data('stage_category')]
    #[In(self::ALLOWED_STAGE_CATEGORIES, strict: true, skipOnEmpty: true, message: 'Invalid stage category.')]
    public string $stageCategory = '';
}
