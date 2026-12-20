<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator\Type;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\Rule\Ip;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Url;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Validates textual and contact UiType field values using Yii3 Validator.
 *
 * Handles: string_input (1001), text_area (1002), email_input (1003), ip_address (1004),
 * autonumber (1005), phone_input (1006), url_input (1007), password_input (1008).
 *
 * @package App\Core\Engine\Application\Validator\Type
 */
final readonly class TextualUiTypeValidator
{
    /** @var string E.164 permissive international phone regex pattern. */
    private const string PHONE_REGEX = '/^\+?[0-9\s\-().]{5,32}$/';

    /** @var string Alphanumeric autonumber sequence regex pattern. */
    private const string AUTONUMBER_REGEX = '/^#?[A-Za-z0-9_\-.\/]+$/';

    private ValidatorInterface $validator;

    public function __construct(?ValidatorInterface $validator = null)
    {
        $this->validator = $validator ?? new Validator();
    }

    /**
     * Validates textual field value.
     *
     * @param FieldMetadata $field Field definition.
     * @param mixed         $value Value to validate.
     * @return string|null Error message or null if valid.
     */
    public function validate(FieldMetadata $field, mixed $value): ?string
    {
        return match ($field->uitypeName) {
            'string_input', 'string', 'text', 'string_text', '1001' => $this->validateStringInput($field, $value),
            'text_area', 'textarea', 'textarea_editor', '1002'      => $this->validateTextArea($field, $value),
            'email_input', 'email', '1003'                          => $this->validateEmail($field, $value),
            'url_input', 'url', 'website', '1007'                   => $this->validateUrl($field, $value),
            'ip_address', '1004'                                    => $this->validateIpAddress($field, $value),
            'phone_input', 'phone', 'tel', '1006'                   => $this->validatePhone($field, $value),
            'autonumber', 'prefix_number', '1005'                   => $this->validateAutonumber($field, $value),
            'password_input', 'password', '1008'                    => $this->validatePassword($field, $value),
            default => null,
        };
    }

    private function validateStringInput(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Length(max: 255);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" cannot exceed 255 characters.', $field->label);
    }

    private function validateTextArea(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Length(max: 65535);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" cannot exceed 65,535 characters.', $field->label);
    }

    private function validateEmail(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Email(checkDns: false, enableIdn: true);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a valid email address.', $field->label);
    }

    private function validateUrl(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = trim((string) $value);
        if (
            !str_contains($stringVal, '..')
            && !str_contains($stringVal, '//')
            && preg_match('#^/[A-Za-z0-9_\-][A-Za-z0-9_\-./]*$#', $stringVal) === 1
        ) {
            return null;
        }
        if (str_starts_with($stringVal, '/') || str_starts_with($stringVal, '\\')) {
            return sprintf('Field "%s" must be a valid URL starting with http:// or https://.', $field->label);
        }
        if (!preg_match('#^https?://#i', $stringVal)) {
            $stringVal = 'https://' . $stringVal;
        }

        $rule = new Url(validSchemes: ['http', 'https']);
        $result = $this->validator->validate($stringVal, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a valid URL starting with http:// or https://.', $field->label);
    }

    private function validateIpAddress(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Ip(allowIpv4: true, allowIpv6: true);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a valid IPv4 or IPv6 address.', $field->label);
    }

    private function validatePhone(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Regex(self::PHONE_REGEX);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a valid phone number (5-32 digits/symbols).', $field->label);
    }

    private function validateAutonumber(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Regex(self::AUTONUMBER_REGEX);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" contains invalid characters for an autonumber prefix.', $field->label);
    }

    private function validatePassword(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = (string) $value;
        if (str_starts_with($stringVal, '••••') || str_starts_with($stringVal, 'enc:v1:')) {
            return null; // Preserved masked/encrypted secret
        }

        $rule = new Length(min: 8, max: 255);
        $result = $this->validator->validate($stringVal, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" password must be between 8 and 255 characters.', $field->label);
    }
}
