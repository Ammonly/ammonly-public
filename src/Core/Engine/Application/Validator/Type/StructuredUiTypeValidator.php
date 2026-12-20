<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Validator\Type;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use Yiisoft\Validator\Rule\Integer;
use Yiisoft\Validator\Rule\Json;
use Yiisoft\Validator\Validator;
use Yiisoft\Validator\ValidatorInterface;

/**
 * Validates complex structured JSON and relational UiType field values using Yii3 Validator.
 *
 * Handles: json_display (8002), fields_selector (6003), tree_select (6009),
 * event_attendees (7006), reminder_builder (6007), multi_image (8003), relation_polymorphic (7008),
 * entity_reference (7001), autocomplete (7002), module_reference (7003), user_reference (7004),
 * relation_1m_picklist (7005), relation_1m (7007).
 *
 * @package App\Core\Engine\Application\Validator\Type
 */
final readonly class StructuredUiTypeValidator
{
    private ValidatorInterface $validator;

    public function __construct(?ValidatorInterface $validator = null)
    {
        $this->validator = $validator ?? new Validator();
    }

    /**
     * Validates structured or relational field value.
     *
     * @param FieldMetadata $field Field definition.
     * @param mixed         $value Value to validate.
     * @return string|null Error message or null if valid.
     */
    public function validate(FieldMetadata $field, mixed $value): ?string
    {
        return match ($field->uitypeName) {
            'json_display', 'json', 'json_editor', 'json_array', '8002',
            'fields_selector', 'multi_field_select', '6003',
            'tree_select', '6009'                   => $this->validateGenericJson($field, $value),
            'reminder_builder', '6007'              => $this->validateReminderBuilder($field, $value),
            'event_attendees', '7006'               => $this->validateEventAttendees($field, $value),
            'shared_emails', '7009'                 => $this->validateSharedEmails($field, $value),
            'multi_image', 'images_gallery', '8003' => $this->validateMultiImage($field, $value),
            'relation_polymorphic', '7008'          => $this->validatePolymorphic($field, $value),
            'entity_reference', 'entity_relation', 'lookup', 'reference', '7001',
            'autocomplete', '7002',
            'module_reference', 'module_relation', '7003',
            'user_reference', 'relation_user', 'user', 'owner', '7004',
            'relation_1m_picklist', '7005',
            'relation_1m', 'relation', 'relation_select', '7007' => $this->validateRelationalFk($field, $value),
            default => null,
        };
    }

    private function validateGenericJson(FieldMetadata $field, mixed $value): ?string
    {
        if (is_array($value)) {
            return null;
        }

        $stringVal = trim((string) $value);
        if ($stringVal === '') {
            return null;
        }

        $rule = new Json();
        $result = $this->validator->validate($stringVal, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must be valid JSON content.', $field->label);
    }

    private function validateReminderBuilder(FieldMetadata $field, mixed $value): ?string
    {
        $items = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($items)) {
            return sprintf('Field "%s" must be a valid JSON array of reminder rules.', $field->label);
        }

        foreach ($items as $item) {
            $itemError = $this->validateReminderItem($field, $item);
            if ($itemError !== null) {
                return $itemError;
            }
        }

        return null;
    }

    private function validateReminderItem(FieldMetadata $field, mixed $item): ?string
    {
        if (!is_array($item) || empty($item['type']) || !isset($item['value']) || empty($item['unit'])) {
            return sprintf(
                'Field "%s" contains malformed reminder item (requires type, value, unit).',
                $field->label
            );
        }

        if (!in_array($item['type'], ['notification', 'email', 'sms'], true)) {
            return sprintf(
                'Field "%s" has unsupported reminder channel: "%s".',
                $field->label,
                (string) $item['type']
            );
        }

        return null;
    }

    private function validateEventAttendees(FieldMetadata $field, mixed $value): ?string
    {
        $parsed = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($parsed)) {
            return sprintf('Field "%s" must be valid attendees JSON object.', $field->label);
        }

        if (isset($parsed['attendees']) && !is_array($parsed['attendees'])) {
            return sprintf('Field "%s" attendees property must be an array.', $field->label);
        }

        return null;
    }

    private function validateSharedEmails(FieldMetadata $field, mixed $value): ?string
    {
        $items = $this->decodeSharedEmailItems($value);
        if ($items === null) {
            return sprintf('Field "%s" must be a valid JSON array of shared email entries.', $field->label);
        }

        foreach ($items as $item) {
            $itemErr = $this->validateSingleSharedEmailItem($field, $item);
            if ($itemErr !== null) {
                return $itemErr;
            }
        }

        return null;
    }

    /** @return list<mixed>|null */
    private function decodeSharedEmailItems(mixed $value): ?array
    {
        if (is_array($value)) {
            return isset($value['email']) ? [$value] : array_values($value);
        }
        $str = trim((string) $value);
        if ($str === '' || $str === '[]') {
            return [];
        }
        $decoded = json_decode($str, true);
        $list = is_array($decoded) && isset($decoded['email']) ? [$decoded] : $decoded;

        return is_array($list) ? array_values($list) : null;
    }

    private function validateSingleSharedEmailItem(FieldMetadata $field, mixed $item): ?string
    {
        $email = '';
        if (is_array($item)) {
            $email = trim((string) ($item['email'] ?? ''));
        } elseif (is_string($item)) {
            $email = trim($item);
        }
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return sprintf('Field "%s" contains an invalid email address.', $field->label);
        }

        return null;
    }

    private function validateMultiImage(FieldMetadata $field, mixed $value): ?string
    {
        $items = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($items)) {
            return sprintf('Field "%s" must be a valid JSON array of gallery image items.', $field->label);
        }

        foreach ($items as $item) {
            $itemError = $this->validateMultiImageItem($field, $item);
            if ($itemError !== null) {
                return $itemError;
            }
        }

        return null;
    }

    private function validateMultiImageItem(FieldMetadata $field, mixed $item): ?string
    {
        if (!is_array($item)) {
            return sprintf('Field "%s" must contain valid gallery image objects.', $field->label);
        }

        $rawPath = $item['path'] ?? null;
        $rawUrl = $item['url'] ?? null;
        $typesValid = ($rawPath === null || is_string($rawPath)) && ($rawUrl === null || is_string($rawUrl));
        $path = is_string($rawPath) ? trim($rawPath) : '';
        $url = is_string($rawUrl) ? trim($rawUrl) : '';

        if ($typesValid && $path === '' && $url === '') {
            return sprintf('Field "%s" image entry missing path or url target.', $field->label);
        }

        $targetValid = $typesValid
            && ($path === '' || $this->isSafeImagePath($path))
            && ($url === '' || $this->isSafeImageUrl($url));

        return $targetValid ? null : sprintf('Field "%s" contains an unsafe image path or url.', $field->label);
    }

    private function hasTraversalOrControlChars(string $target): bool
    {
        return str_contains($target, '..')
            || str_contains($target, '\\')
            || preg_match('/[\x00-\x20\x7f]|%(?:2e|2f|5c|25)/i', $target) === 1;
    }

    private function isSafeImagePath(string $path): bool
    {
        if ($this->hasTraversalOrControlChars($path) || str_starts_with($path, '//')) {
            return false;
        }

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $path) === 1) {
            return false;
        }

        return preg_match('#^/?[a-zA-Z0-9_\-./]+$#', $path) === 1;
    }

    private function isSafeImageUrl(string $url): bool
    {
        if ($this->hasTraversalOrControlChars($url) || str_starts_with($url, '//')) {
            return false;
        }

        if (preg_match('#^/(?:storage|uploads)/[a-zA-Z0-9_\-./]+$#', $url) === 1) {
            return true;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array($scheme, ['http', 'https'], true);
    }

    private function validatePolymorphic(FieldMetadata $field, mixed $value): ?string
    {
        $stringVal = trim((string) $value);
        if (!preg_match('/^[a-z0-9_]+:\d+$/i', $stringVal)) {
            return sprintf('Field "%s" must follow polymorphic format (module_name:record_id).', $field->label);
        }

        return null;
    }

    private function validateRelationalFk(FieldMetadata $field, mixed $value): ?string
    {
        $allowsStringKey = ($field->relationKey !== '' && $field->relationKey !== 'id')
            || in_array($field->uitypeName, ['module_reference', '7003'], true);
        if ($allowsStringKey && is_string($value) && preg_match('/^[a-z0-9_\-]{1,64}$/i', $value) === 1) {
            return null;
        }

        $rule = new Integer(min: 1);
        $result = $this->validator->validate($value, [$rule]);

        return $result->isValid()
            ? null
            : sprintf('Field "%s" must reference a valid positive entity ID.', $field->label);
    }
}
