<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for setting user language locale.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class SetLocaleDto
{
    #[Required(message: 'Locale is required.')]
    #[Regex(
        pattern: TranslationSecurityValidator::LOCALE_REGEX,
        message: 'Locale must be in ISO format (e.g. en, pl, en_US).'
    )]
    public string $locale = '';
}
