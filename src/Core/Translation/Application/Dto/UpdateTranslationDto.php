<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for updating message translation.
 *
 * @package App\Core\Translation\Application\Dto
 */
final class UpdateTranslationDto
{
    #[Required(message: 'Translation is required.')]
    #[Length(max: 10000, greaterThanMaxMessage: 'Translation cannot exceed 10000 characters.')]
    public string $translation = '';
}
