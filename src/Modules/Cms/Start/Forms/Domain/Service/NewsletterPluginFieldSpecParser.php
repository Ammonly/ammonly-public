<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Forms\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;

/**
 * Parses and validates configurable Contact field definitions (`form_fields`) for `NewsletterPluginBlock`.
 *
 * Defaults to 3 required fields (`first_name`, `last_name`, `email`) when unconfigured, restricts field keys
 * strictly to safe Contact attributes, and always guarantees `email` is present and required.
 */
final class NewsletterPluginFieldSpecParser
{
    /**
     * @var array<string, array{
     *     uitype_id: int,
     *     uitype_name: string,
     *     default_label: string,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }>
     */
    public const array ALLOWED_CONTACT_FIELDS = [
        'first_name' => [
            'uitype_id'     => UiTypeId::StringInput->value,
            'uitype_name'   => 'string_input',
            'default_label' => 'First name',
            'input_type'    => 'text',
            'max_length'    => 64,
            'autocomplete'  => 'given-name',
        ],
        'last_name' => [
            'uitype_id'     => UiTypeId::StringInput->value,
            'uitype_name'   => 'string_input',
            'default_label' => 'Last name',
            'input_type'    => 'text',
            'max_length'    => 64,
            'autocomplete'  => 'family-name',
        ],
        'email' => [
            'uitype_id'     => UiTypeId::EmailInput->value,
            'uitype_name'   => 'email_input',
            'default_label' => 'Email address',
            'input_type'    => 'email',
            'max_length'    => 191,
            'autocomplete'  => 'email',
        ],
        'phone' => [
            'uitype_id'     => UiTypeId::PhoneInput->value,
            'uitype_name'   => 'phone_input',
            'default_label' => 'Phone',
            'input_type'    => 'tel',
            'max_length'    => 64,
            'autocomplete'  => 'tel',
        ],
        'secondary_phone' => [
            'uitype_id'     => UiTypeId::PhoneInput->value,
            'uitype_name'   => 'phone_input',
            'default_label' => 'Secondary phone',
            'input_type'    => 'tel',
            'max_length'    => 64,
            'autocomplete'  => 'tel',
        ],
        'c_o' => [
            'uitype_id'     => UiTypeId::StringInput->value,
            'uitype_name'   => 'string_input',
            'default_label' => 'Company',
            'input_type'    => 'text',
            'max_length'    => 191,
            'autocomplete'  => 'organization',
        ],
        'job_title' => [
            'uitype_id'     => UiTypeId::StringInput->value,
            'uitype_name'   => 'string_input',
            'default_label' => 'Job title',
            'input_type'    => 'text',
            'max_length'    => 128,
            'autocomplete'  => 'organization-title',
        ],
        'address_city' => [
            'uitype_id'     => UiTypeId::StringInput->value,
            'uitype_name'   => 'string_input',
            'default_label' => 'City',
            'input_type'    => 'text',
            'max_length'    => 128,
            'autocomplete'  => 'address-level2',
        ],
        'address_country' => [
            'uitype_id'     => UiTypeId::StringInput->value,
            'uitype_name'   => 'string_input',
            'default_label' => 'Country',
            'input_type'    => 'text',
            'max_length'    => 64,
            'autocomplete'  => 'country-name',
        ],
    ];

    /**
     * Parses `form_fields` from JSON (`[{"field_key":"first_name","label":"First name","required":true}]`),
     * compact DSL (`first_name:First name:1; last_name:Last name:1; email:Email:1`), or array specs.
     *
     * @return list<array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }>
     */
    public static function parse(mixed $raw, bool $includeLastNameDefault = true): array
    {
        $rawItems = self::decodeRawItems($raw);
        if ($rawItems === []) {
            return self::defaultFields($includeLastNameDefault);
        }

        $parsed = [];
        foreach ($rawItems as $entry) {
            $normalized = self::normalizeSingleEntry($entry);
            if ($normalized !== null && !isset($parsed[$normalized['field_key']])) {
                $parsed[$normalized['field_key']] = $normalized;
            }
        }
        if ($parsed === []) {
            return self::defaultFields($includeLastNameDefault);
        }

        if (!isset($parsed['email'])) {
            $parsed['email'] = self::buildFieldSpec('email', null, true);
        } else {
            $parsed['email']['required'] = true;
        }

        return array_values($parsed);
    }

    /**
     * @return list<array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }>
     */
    public static function defaultFields(bool $includeLastName = true): array
    {
        $fields = [self::buildFieldSpec('first_name', null, true)];
        if ($includeLastName) {
            $fields[] = self::buildFieldSpec('last_name', null, true);
        }
        $fields[] = self::buildFieldSpec('email', null, true);

        return $fields;
    }

    /** @return list<mixed> */
    private static function decodeRawItems(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values($raw);
        }
        $trimmed = is_string($raw) ? trim($raw) : '';
        if ($trimmed === '') {
            return [];
        }
        $decoded = str_starts_with($trimmed, '[') ? json_decode($trimmed, true) : null;
        $rawParts = preg_split('/[;,]+/u', $trimmed);
        $parts = is_array($rawParts) ? $rawParts : [];

        return is_array($decoded)
            ? array_values($decoded)
            : array_values(array_filter(array_map('trim', $parts)));
    }

    /**
     * @return array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }|null
     */
    private static function normalizeSingleEntry(mixed $entry): ?array
    {
        if (is_string($entry)) {
            $parts = array_map('trim', explode(':', $entry, 3));
            $key = strtolower($parts[0] ?? '');
            $label = isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null;
            $req = !isset($parts[2]) || $parts[2] === '' || in_array(strtolower($parts[2]), ['1', 'true', 'req'], true);
        } elseif (is_array($entry)) {
            $key = strtolower(trim((string) ($entry['field_key'] ?? ($entry['key'] ?? ''))));
            $rawLabel = trim((string) ($entry['label'] ?? ''));
            $label = $rawLabel !== '' ? $rawLabel : null;
            $rawReq = $entry['required'] ?? true;
            $req = is_bool($rawReq)
                ? $rawReq
                : in_array(strtolower(trim((string) $rawReq)), ['1', 'true', 'yes', 'on'], true);
        } else {
            return null;
        }

        return isset(self::ALLOWED_CONTACT_FIELDS[$key]) ? self::buildFieldSpec($key, $label, $req) : null;
    }

    /**
     * @return array{
     *     field_key: string,
     *     label: string,
     *     required: bool,
     *     input_type: string,
     *     max_length: int,
     *     autocomplete: string
     * }
     */
    private static function buildFieldSpec(string $key, ?string $customLabel, bool $required): array
    {
        $meta = self::ALLOWED_CONTACT_FIELDS[$key];
        $safeLabel = $customLabel !== null && trim($customLabel) !== ''
            ? mb_substr(trim($customLabel), 0, 96, 'UTF-8')
            : $meta['default_label'];

        return [
            'field_key'    => $key,
            'uitype_id'    => $meta['uitype_id'],
            'uitype_name'  => $meta['uitype_name'],
            'label'        => $safeLabel,
            'required'     => $key === 'email' ? true : $required,
            'input_type'   => $meta['input_type'],
            'max_length'   => $meta['max_length'],
            'autocomplete' => $meta['autocomplete'],
        ];
    }

    /**
     * Builds the canonical UIType field specification map for `DeclarativeFieldPayloadNormalizer`.
     *
     * @param list<string>|null $onlyKeys
     * @return array<string, array{
     *     uitype_id: int,
     *     uitype_name: string,
     *     label: string,
     *     required: bool,
     *     max_length: int
     * }>
     */
    public static function buildEngineFieldSpecs(?array $onlyKeys = null): array
    {
        $specs = [];
        foreach (self::ALLOWED_CONTACT_FIELDS as $fieldKey => $meta) {
            if ($onlyKeys !== null && !in_array($fieldKey, $onlyKeys, true)) {
                continue;
            }
            $specs[$fieldKey] = [
                'uitype_id'   => $meta['uitype_id'],
                'uitype_name' => $meta['uitype_name'],
                'label'       => $meta['default_label'],
                'required'    => $fieldKey === 'email',
                'max_length'  => $meta['max_length'],
            ];
        }

        return $specs;
    }
}
