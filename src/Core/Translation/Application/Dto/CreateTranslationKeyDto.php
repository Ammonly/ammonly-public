<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Domain\Security\TranslationSecurityValidator;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for creating translation keys and initial translations.
 *
 * @package App\Core\Translation\Application\Dto
 */
final class CreateTranslationKeyDto
{
    #[Required(message: 'Category is required.')]
    #[Regex(
        pattern: TranslationSecurityValidator::CATEGORY_REGEX,
        message: 'Category must contain 1 to 64 alphanumeric or underscore characters.'
    )]
    public string $category = '';

    #[Required(message: 'Message key is required.')]
    #[Regex(
        pattern: TranslationSecurityValidator::KEY_REGEX,
        message: 'Message key must contain 1 to 128 valid key characters.'
    )]
    public string $message_key = '';

    #[Required(message: 'Default English message is required.')]
    #[Length(max: 10000, greaterThanMaxMessage: 'Default message cannot exceed 10000 characters.')]
    public string $default_message = '';

    #[Length(max: 10000, greaterThanMaxMessage: 'Translation cannot exceed 10000 characters.', skipOnEmpty: true)]
    public string $translation = '';

    #[Length(max: 500, greaterThanMaxMessage: 'Description cannot exceed 500 characters.', skipOnEmpty: true)]
    public ?string $description = null;

    public function __get(string $name): mixed
    {
        return match ($name) {
            'messageKey'     => $this->message_key,
            'defaultMessage' => $this->default_message,
            default          => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'messageKey'     => $this->message_key = (string) $value,
            'defaultMessage' => $this->default_message = (string) $value,
            default          => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['messageKey', 'defaultMessage'], true);
    }
}
