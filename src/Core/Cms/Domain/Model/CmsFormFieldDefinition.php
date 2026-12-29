<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;

/**
 * Immutable Value Object describing a single declarative `UIType`-backed field inside a `cms_form` schema.
 *
 * @package App\Core\Cms\Domain\Model
 */
final readonly class CmsFormFieldDefinition
{
    private const string DEFAULT_UITYPE_NAME = 'string_input';

    /**
     * Safe curated `UIType` catalog allowed inside public/portal CMS forms.
     *
     * @var array<int, array{name: string, input_type: string, default_max: int}>
     */
    public const array ALLOWED_UITYPES = [
        UiTypeId::StringInput->value   => [
            'name' => self::DEFAULT_UITYPE_NAME, 'input_type' => 'text', 'default_max' => 191,
        ],
        UiTypeId::TextArea->value      => ['name' => 'text_area', 'input_type' => 'textarea', 'default_max' => 4000],
        UiTypeId::EmailInput->value    => ['name' => 'email_input', 'input_type' => 'email', 'default_max' => 191],
        UiTypeId::PhoneInput->value    => ['name' => 'phone_input', 'input_type' => 'tel', 'default_max' => 64],
        UiTypeId::UrlInput->value      => ['name' => 'url_input', 'input_type' => 'url', 'default_max' => 255],
        UiTypeId::IntegerNumber->value => ['name' => 'integer_number', 'input_type' => 'number', 'default_max' => 32],
        UiTypeId::DecimalNumber->value => ['name' => 'decimal_number', 'input_type' => 'number', 'default_max' => 32],
        UiTypeId::DatePicker->value    => ['name' => 'date_picker', 'input_type' => 'date', 'default_max' => 16],
        UiTypeId::BooleanToggle->value => ['name' => 'boolean_toggle', 'input_type' => 'checkbox', 'default_max' => 8],
        UiTypeId::SingleSelect->value  => ['name' => 'single_select', 'input_type' => 'select', 'default_max' => 128],
        UiTypeId::MultiSelect->value   => [
            'name' => 'multi_select', 'input_type' => 'multiselect', 'default_max' => 512,
        ],
    ];

    private const array SMART_PATTERN_SHORTCUTS = [
        'tax_id'      => '^[A-Za-z0-9\\- ]{8,24}$',
        'nip'         => '^(?:PL)?\\d{10}$',
        'postal_code' => '^[A-Za-z0-9\\- ]{3,12}$',
    ];

    public string $uitypeName;
    public int $widthColumns;

    /**
     * @param array<string, string>                                    $labels
     * @param array<string, string>                                    $placeholders
     * @param list<array{value: string, labels: array<string, string>}> $options
     */
    public function __construct(
        public string $fieldKey,
        public int $uitypeId = UiTypeId::StringInput->value,
        public array $labels = [],
        public array $placeholders = [],
        public bool $required = false,
        public int $maxLength = 191,
        public array $options = [],
        public ?string $inputPattern = null,
        int $widthColumns = 12,
        public string $autocomplete = 'off',
    ) {
        $meta = self::ALLOWED_UITYPES[$this->uitypeId] ?? self::ALLOWED_UITYPES[UiTypeId::StringInput->value];
        $this->uitypeName = $meta['name'];
        $this->widthColumns = in_array($widthColumns, [4, 6, 12], true) ? $widthColumns : 12;
    }

    /**
     * @param array<string, mixed> $raw
     */
    public static function fromArray(array $raw): ?self
    {
        $rawKey = strtolower(trim((string) ($raw['field_key'] ?? ($raw['key'] ?? ''))));
        $cleanKey = trim(preg_replace('/[^\w]/', '_', $rawKey) ?? '', '_');
        if ($cleanKey === '' || preg_match('/^[a-z]\w{0,63}$/', $cleanKey) !== 1) {
            return null;
        }

        $uitypeId = (int) ($raw['uitype_id'] ?? ($raw['uitype'] ?? UiTypeId::StringInput->value));
        if (!isset(self::ALLOWED_UITYPES[$uitypeId])) {
            $uitypeId = UiTypeId::StringInput->value;
        }
        $defaultMax = self::ALLOWED_UITYPES[$uitypeId]['default_max'];
        $maxLen = isset($raw['max_length']) && is_numeric($raw['max_length'])
            ? max(1, min(8000, (int) $raw['max_length']))
            : $defaultMax;
        $fallbackLbl = $raw['label'] ?? ucfirst(str_replace('_', ' ', $cleanKey));
        $labels = self::parseLocaleMap($raw['labels'] ?? null, $fallbackLbl);
        $placeholders = self::parseLocaleMap($raw['placeholders'] ?? null, $raw['placeholder'] ?? '');
        $choiceTypes = [UiTypeId::SingleSelect->value, UiTypeId::MultiSelect->value];
        $options = in_array($uitypeId, $choiceTypes, true) ? self::parseOptions($raw['options'] ?? []) : [];
        $pattern = self::normalizeInputPattern($raw['input_pattern'] ?? ($raw['validation_pattern'] ?? null));
        $auto = self::sanitizeAutocomplete((string) ($raw['autocomplete'] ?? ''), $cleanKey);

        return new self(
            fieldKey: $cleanKey,
            uitypeId: $uitypeId,
            labels: $labels,
            placeholders: $placeholders,
            required: self::toBool($raw['required'] ?? false),
            maxLength: $maxLen,
            options: $options,
            inputPattern: $pattern,
            widthColumns: (int) ($raw['width_columns'] ?? ($raw['width'] ?? 12)),
            autocomplete: $auto,
        );
    }

    public function labelForLocale(string $locale): string
    {
        $lang = strtolower(substr(trim($locale), 0, 2));
        $firstKey = array_key_first($this->labels);
        $firstVal = $firstKey !== null ? $this->labels[$firstKey] : '';

        return $this->labels[$lang]
            ?? $this->labels['en']
            ?? ($firstVal !== '' ? $firstVal : ucfirst(str_replace('_', ' ', $this->fieldKey)));
    }

    public function placeholderForLocale(string $locale): string
    {
        $lang = strtolower(substr(trim($locale), 0, 2));

        return $this->placeholders[$lang] ?? $this->placeholders['en'] ?? '';
    }

    public function htmlInputType(): string
    {
        return self::ALLOWED_UITYPES[$this->uitypeId]['input_type'] ?? 'text';
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function localizedOptions(string $locale): array
    {
        $lang = strtolower(substr(trim($locale), 0, 2));
        $out = [];
        foreach ($this->options as $opt) {
            $lbl = $opt['labels'][$lang] ?? $opt['labels']['en'] ?? (reset($opt['labels']) ?: $opt['value']);
            $out[] = ['value' => $opt['value'], 'label' => $lbl];
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public function allowedOptionValues(): array
    {
        return array_map(static fn(array $opt): string => $opt['value'], $this->options);
    }

    /**
     * @return array{
     *     uitype_id: int,
     *     uitype_name: string,
     *     label: string,
     *     required: bool,
     *     max_length: int,
     *     input_pattern: ?string
     * }
     */
    public function toEngineFieldSpec(string $locale = 'en'): array
    {
        return [
            'uitype_id'     => $this->uitypeId,
            'uitype_name'   => $this->uitypeName,
            'label'         => $this->labelForLocale($locale),
            'required'      => $this->required,
            'max_length'    => $this->maxLength,
            'input_pattern' => $this->inputPattern,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'field_key'     => $this->fieldKey,
            'uitype_id'     => $this->uitypeId,
            'uitype_name'   => $this->uitypeName,
            'labels'        => $this->labels,
            'placeholders'  => $this->placeholders,
            'required'      => $this->required,
            'max_length'    => $this->maxLength,
            'options'       => $this->options,
            'input_pattern' => $this->inputPattern,
            'width_columns' => $this->widthColumns,
            'autocomplete'  => $this->autocomplete,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function parseLocaleMap(mixed $rawMap, mixed $fallbackScalar): array
    {
        $out = [];
        if (is_array($rawMap)) {
            foreach ($rawMap as $lang => $text) {
                $code = strtolower(substr(trim((string) $lang), 0, 5));
                $clean = is_scalar($text) ? mb_substr(trim(strip_tags((string) $text)), 0, 160, 'UTF-8') : '';
                if ($code !== '' && $clean !== '') {
                    $out[$code] = $clean;
                }
            }
        }
        $fallback = is_scalar($fallbackScalar)
            ? mb_substr(trim(strip_tags((string) $fallbackScalar)), 0, 160, 'UTF-8')
            : '';
        if ($out === [] && $fallback !== '') {
            $out['en'] = $fallback;
        }

        return $out;
    }

    /**
     * @return list<array{value: string, labels: array<string, string>}>
     */
    private static function parseOptions(mixed $rawOptions): array
    {
        if (is_string($rawOptions)) {
            $rawOptions = array_filter(array_map('trim', preg_split('/[\r\n;,]+/', $rawOptions) ?: []));
        }
        if (!is_array($rawOptions)) {
            return [];
        }

        $parsed = [];
        foreach ($rawOptions as $item) {
            $opt = self::parseSingleOption($item);
            if ($opt !== null) {
                $parsed[] = $opt;
            }
        }

        return array_slice($parsed, 0, 50);
    }

    /**
     * @return array{value: string, labels: array<string, string>}|null
     */
    private static function parseSingleOption(mixed $item): ?array
    {
        $result = null;
        if (is_string($item)) {
            $parts = array_map('trim', explode(':', $item, 2));
            $val = preg_replace('/[^\w\-]/', '_', strtolower($parts[0])) ?? '';
            if ($val !== '') {
                $result = ['value' => substr($val, 0, 64), 'labels' => ['en' => $parts[1] ?? $parts[0]]];
            }
        } elseif (is_array($item)) {
            $rawVal = trim((string) ($item['value'] ?? ''));
            $val = preg_replace('/[^\w\-]/', '_', strtolower($rawVal)) ?? '';
            if ($val !== '') {
                $result = [
                    'value'  => substr($val, 0, 64),
                    'labels' => self::parseLocaleMap($item['labels'] ?? null, $item['label'] ?? $val),
                ];
            }
        }

        return $result;
    }

    private static function normalizeInputPattern(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $clean = trim($raw);
        $lower = strtolower($clean);

        return self::SMART_PATTERN_SHORTCUTS[$lower] ?? mb_substr($clean, 0, 160, 'UTF-8');
    }

    private static function sanitizeAutocomplete(string $raw, string $fieldKey): string
    {
        $clean = preg_replace('/[^a-z\-]/', '', strtolower(trim($raw))) ?? '';
        if ($clean !== '') {
            return substr($clean, 0, 32);
        }

        return match ($fieldKey) {
            'email'        => 'email',
            'phone'        => 'tel',
            'first_name'   => 'given-name',
            'last_name'    => 'family-name',
            'full_name'    => 'name',
            'company_name' => 'organization',
            default        => 'off',
        };
    }

    private static function toBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true);
    }
}
