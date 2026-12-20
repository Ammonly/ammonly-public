<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator\Type;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\MultiSelectTransformer;
use App\Core\Engine\Domain\Model\FieldMetadata;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Validates choice, dictionary, visual token, and domain UiType field values.
 *
 * Handles: boolean_toggle (5001), favorite (5002), pin (5003), single_select (6001),
 * icon_picker (6002), field_sort_selector (6004), color_picker (6005), timezone (6006),
 * event_recurrence (6008), special_access (6010), multi_domain (6011), avatar_picker (6012),
 * badge_status (8001).
 *
 * @package App\Core\Engine\Application\Validator\Type
 */
final readonly class SelectionUiTypeValidator
{
    /** @var string Predefined color token or hex color regex. */
    private const string COLOR_REGEX = '/^(#(?:[a-f0-9]{3}|[a-f0-9]{6})|[a-z]{3,20})$/i';

    /** @var string Safe Bootstrap / Tabler icon class regex. */
    private const string ICON_REGEX = '/^[a-z0-9\-_ ]{1,64}$/i';

    /** @var string Safe SQL field name regex preventing injection in sort selector. */
    private const string FIELD_NAME_REGEX = '/^[a-z0-9_]{1,64}$/i';

    /** @var string RFC 5545 iCalendar recurrence rule regex. */
    private const string RECURRENCE_REGEX = '/^FREQ=(?:DAILY|WEEKLY|MONTHLY|YEARLY)(?:;[A-Z0-9=,\-]+)*$/i';

    /** @var string FQDN domain regex (RFC 1035). */
    private const string DOMAIN_REGEX = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i';

    /** @var string Safe SVG avatar path or trusted avatar URL pattern. */
    private const string AVATAR_REGEX
        = '#^(/assets/images/(?:avatars|brands|shop)/[a-zA-Z0-9_\-./]+|https?://[a-zA-Z0-9_\-./]+)$#';

    /** @var string Safe picklist option key regex. */
    private const string PICKLIST_KEY_REGEX = '/^[a-z0-9_\-.:]{1,64}$/i';

    private ValidatorInterface $validator;

    public function __construct(?ValidatorInterface $validator = null)
    {
        $this->validator = $validator ?? new Validator();
    }

    /**
     * Validates selection/state field value.
     *
     * @param FieldMetadata $field Field definition.
     * @param mixed         $value Value to validate.
     * @return string|null Error message or null if valid.
     */
    public function validate(FieldMetadata $field, mixed $value): ?string
    {
        return match ($field->uitypeName) {
            'boolean_toggle', 'boolean', 'toggle', 'checkbox', '5001' => $this->validateBoolean($field, $value),
            'favorite', '5002', 'pin', '5003', 'pinned'               => $this->validateBinaryFlag($field, $value),
            'icon_picker', '6002'                                     => $this->validateIcon($field, $value),
            'field_sort_selector', 'field_select', '6004'             => $this->validateFieldSort($field, $value),
            'color_picker', 'color', '6005'                           => $this->validateColor($field, $value),
            'timezone', '6006'                                        => $this->validateTimezone($field, $value),
            'event_recurrence', '6008'                                => $this->validateRecurrence($field, $value),
            'special_access', '6010', 'record_status'                 => $this->validateSpecialAccess($field, $value),
            'multi_domain', 'domains_input', '6011'                   => $this->validateMultiDomain($field, $value),
            'avatar_picker', 'avatar_photo_picker', '6012'            => $this->validateAvatar($field, $value),
            'multi_select', '6015'                                    => $this->validateMultiSelect($field, $value),
            'badge_status', '8001'                                    => $this->validateBadgeStatus($field, $value),
            default => null,
        };
    }

    private function validateMultiSelect(FieldMetadata $field, mixed $value): ?string
    {
        $shapeError = $this->validateMultiSelectRawShape($field, $value);
        if ($shapeError !== null) {
            return $shapeError;
        }

        $keys = MultiSelectTransformer::parseKeys($value);
        if ($keys === []) {
            return $field->isMandatory ? sprintf('Field "%s" is required.', $field->label) : null;
        }

        return $this->validateMultiSelectKeys($field, $keys);
    }

    private function validateMultiSelectRawShape(FieldMetadata $field, mixed $value): ?string
    {
        if (!is_array($value) && !is_scalar($value)) {
            return sprintf('Field "%s" must be a valid array of picklist options.', $field->label);
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if (str_starts_with($trimmed, '[') && !is_array(json_decode($trimmed, true))) {
                return sprintf('Field "%s" must be a valid JSON array of picklist keys.', $field->label);
            }
        }

        return null;
    }

    /**
     * @param list<string> $keys
     */
    private function validateMultiSelectKeys(FieldMetadata $field, array $keys): ?string
    {
        $hasOptions = $field->filterOptions !== [];
        foreach ($keys as $key) {
            if (!preg_match(self::PICKLIST_KEY_REGEX, $key)) {
                return sprintf('Field "%s" contains invalid option key "%s".', $field->label, $key);
            }
            if ($hasOptions && !array_key_exists($key, $field->filterOptions)) {
                return sprintf('Field "%s" contains unsupported option "%s".', $field->label, $key);
            }
        }

        return null;
    }

    private function validateBoolean(FieldMetadata $field, mixed $value): ?string
    {
        $allowed = [0, 1, '0', '1', true, false, 'true', 'false'];
        $rule = new In($allowed, strict: true);
        $result = $this->validator->validate($value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a boolean value.', $field->label);
    }

    private function validateBinaryFlag(FieldMetadata $field, mixed $value): ?string
    {
        $allowed = [0, 1, '0', '1', true, false];
        $rule = new In($allowed, strict: true);
        $result = $this->validator->validate($value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be an active or inactive state flag.', $field->label);
    }

    private function validateIcon(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Regex(self::ICON_REGEX);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" contains invalid characters for an icon class.', $field->label);
    }

    private function validateFieldSort(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Regex(self::FIELD_NAME_REGEX);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" contains an invalid sort column name.', $field->label);
    }

    private function validateColor(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Regex(self::COLOR_REGEX);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a valid color token or hex code (#RRGGBB).', $field->label);
    }

    private function validateTimezone(FieldMetadata $field, mixed $value): ?string
    {
        $timezones = timezone_identifiers_list();
        $rule = new In($timezones, strict: true);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be a valid IANA timezone identifier (e.g. Europe/Warsaw).', $field->label);
    }

    private function validateRecurrence(FieldMetadata $field, mixed $value): ?string
    {
        $rule = new Regex(self::RECURRENCE_REGEX);
        $result = $this->validator->validate((string) $value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf(
                'Field "%s" must be a valid RFC 5545 recurrence rule (e.g. FREQ=WEEKLY;BYDAY=MO,WE).',
                $field->label
            );
    }

    private function validateSpecialAccess(FieldMetadata $field, mixed $value): ?string
    {
        // 0=Blocked/Hidden, 1=Available, 2=Archived, 3=Deleted
        $allowed = [0, 1, 2, 3, '0', '1', '2', '3'];
        $rule = new In($allowed, strict: true);
        $result = $this->validator->validate($value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf(
                'Field "%s" must be a valid lifecycle state (0=Blocked/Hidden, 1=Available, 2=Archived, 3=Deleted).',
                $field->label
            );
    }

    private function validateMultiDomain(FieldMetadata $field, mixed $value): ?string
    {
        $items = is_array($value)
            ? array_values(array_map('strval', $value))
            : $this->parseDomainString((string) $value);

        foreach ($items as $item) {
            $clean = trim(mb_strtolower((string) preg_replace('#^https?://#i', '', $item)));
            $clean = rtrim((string) preg_replace('~[/:\?#].*$~', '', $clean), '.');

            if ($clean === '') {
                continue;
            }

            if (strlen($clean) > 253 || !preg_match(self::DOMAIN_REGEX, $clean)) {
                return sprintf(
                    'Field "%s" contains invalid domain: "%s". Expected FQDN format.',
                    $field->label,
                    $item
                );
            }
        }

        return null;
    }

    /**
     * @param string $val
     * @return list<string>
     */
    private function parseDomainString(string $val): array
    {
        $trimmed = trim($val);
        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return array_values(array_map('strval', $decoded));
            }
        }

        $tokens = preg_split('/[,;\s]+/', $trimmed);
        return $tokens !== false ? array_values(array_filter($tokens, static fn(string $t) => $t !== '')) : [];
    }

    private function validateAvatar(FieldMetadata $field, mixed $value): ?string
    {
        $raw = is_scalar($value) ? (string) $value : '';
        $hasTraversal = str_contains($raw, '..')
            || str_contains($raw, '\\')
            || preg_match('/%(?:2e|2f|5c|25)/i', $raw) === 1;

        if (!$hasTraversal) {
            $result = $this->validator->validate($raw, [new Regex(self::AVATAR_REGEX)]);
            if ($result->isValid()) {
                return null;
            }
        }

        return sprintf('Field "%s" must point to a valid SVG avatar asset or safe image URL.', $field->label);
    }

    private function validateBadgeStatus(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = trim((string) $value);
        if ($stringVal === '' || strlen($stringVal) > 32 || !preg_match('/^[a-z0-9_\-]+$/i', $stringVal)) {
            return sprintf('Field "%s" status key must be alphanumeric up to 32 characters.', $field->label);
        }

        return null;
    }
}
