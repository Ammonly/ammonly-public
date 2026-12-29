<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;

/**
 * Maps canonical Ammonly `uitype_id` values (`1001..9001`) and module field definitions
 * to typed OpenAPI 3.1 JSON Schema property contracts.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class OpenApiUiTypeSchemaMapper
{
    /**
     * Builds an OpenAPI 3.1 `object` schema for a module's readable or writable field set.
     *
     * @param array<int|string, int|string> $fields       List of field keys or `{field_key => uitype_id}` map.
     * @param array<string, int>            $modUiTypes   Optional `{field_key => uitype_id}` map.
     * @param bool                          $isReadSchema When true, includes system columns and companion keys.
     * @return array<string, mixed>
     */
    public static function fieldsToObjectSchema(
        array $fields,
        array $modUiTypes = [],
        bool $isReadSchema = false,
    ): array {
        $props = $isReadSchema ? self::defaultReadSystemProperties() : [];
        foreach ($fields as $key => $value) {
            [$fieldKey, $uiTypeId] = self::resolveFieldKeyAndUiType($key, $value, $modUiTypes);
            if ($fieldKey === '') {
                continue;
            }
            $props[$fieldKey] = self::schemaForField($fieldKey, $uiTypeId);
            if ($isReadSchema && $fieldKey !== 'id') {
                $props[$fieldKey . '_display'] ??= ['type' => ['string', 'null']];
            }
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => $isReadSchema || $props === [],
            'properties'           => $props,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function defaultReadSystemProperties(): array
    {
        return [
            'id'             => self::schemaForUiType(UiTypeId::IntegerNumber->value),
            'special_access' => self::schemaForUiType(UiTypeId::SpecialAccess->value),
            'created_at'     => self::schemaForUiType(UiTypeId::DateTimePicker->value),
            'updated_at'     => self::schemaForUiType(UiTypeId::DateTimePicker->value),
        ];
    }

    /**
     * @param array<string, int> $modUiTypes
     * @return array{0: string, 1: ?int}
     */
    private static function resolveFieldKeyAndUiType(
        int|string $key,
        int|string $value,
        array $modUiTypes,
    ): array {
        if (is_string($key) && is_int($value)) {
            return [$key, $value];
        }
        $fieldKey = (string) $value;

        return [$fieldKey, isset($modUiTypes[$fieldKey]) ? (int) $modUiTypes[$fieldKey] : null];
    }

    /**
     * Maps a canonical Ammonly `uitype_id` (`1001..9001`) to an OpenAPI 3.1 JSON Schema property definition.
     *
     * @return array<string, mixed>
     */
    public static function schemaForUiType(int $uiTypeId): array
    {
        $uiType = UiTypeId::tryFrom($uiTypeId);
        if ($uiType === null) {
            return ['type' => ['string', 'null']];
        }

        return match (true) {
            $uiType === UiTypeId::EmailInput
                => ['type' => ['string', 'null'], 'format' => 'email'],
            $uiType === UiTypeId::UrlInput
                => ['type' => ['string', 'null'], 'format' => 'uri'],
            $uiType->isSecret()
                => ['type' => ['string', 'null'], 'format' => 'password'],
            in_array($uiType, [UiTypeId::DecimalNumber, UiTypeId::BigIntNumber, UiTypeId::CurrencyAmount], true)
                => ['type' => ['number', 'null']],
            $uiType === UiTypeId::DatePicker
                => ['type' => ['string', 'null'], 'format' => 'date'],
            $uiType === UiTypeId::DateTimePicker || $uiType === UiTypeId::SlaCountdownBadge
                => ['type' => ['string', 'null'], 'format' => 'date-time'],
            $uiType->isBoolean()
                => ['type' => ['boolean', 'null']],
            $uiType === UiTypeId::IntegerNumber
                || $uiType === UiTypeId::SpecialAccess
                || $uiType === UiTypeId::StarRating
                || $uiType->isForeignKeyRelation()
                => ['type' => ['integer', 'null']],
            $uiType === UiTypeId::JsonDisplay
                => ['type' => ['object', 'array', 'null']],
            $uiType->isStructuredJson()
                => ['type' => ['array', 'object', 'null']],
            default
                => ['type' => ['string', 'null']],
        };
    }

    /**
     * Resolves an OpenAPI 3.1 property schema from an explicit `uitype_id` or canonical column name conventions.
     *
     * @return array<string, mixed>
     */
    public static function schemaForField(string $fieldKey, ?int $uiTypeId = null): array
    {
        if ($uiTypeId !== null && $uiTypeId > 0) {
            return self::schemaForUiType($uiTypeId);
        }

        $key = strtolower(trim($fieldKey));
        $intKeys = ['id', 'owner', 'created_by', 'updated_by', 'deleted_by', 'sort_order', 'special_access'];
        $numKeys = ['price', 'subtotal', 'grand_total', 'net_total', 'gross_total', 'amount'];

        return match (true) {
            in_array($key, $intKeys, true) || str_ends_with($key, '_id') || str_ends_with($key, '_count')
                => self::schemaForUiType(UiTypeId::IntegerNumber->value),
            str_starts_with($key, 'is_')
                || str_starts_with($key, 'has_')
                || str_starts_with($key, 'require_')
                || str_starts_with($key, 'requires_')
                => self::schemaForUiType(UiTypeId::BooleanToggle->value),
            $key === 'email' || str_ends_with($key, '_email')
                => self::schemaForUiType(UiTypeId::EmailInput->value),
            str_ends_with($key, '_date')
                => self::schemaForUiType(UiTypeId::DatePicker->value),
            str_ends_with($key, '_at') || str_ends_with($key, '_until')
                => self::schemaForUiType(UiTypeId::DateTimePicker->value),
            in_array($key, $numKeys, true)
                || str_ends_with($key, '_amount')
                || str_ends_with($key, '_total')
                || str_ends_with($key, '_price')
                || str_ends_with($key, '_rate')
                => self::schemaForUiType(UiTypeId::DecimalNumber->value),
            str_ends_with($key, '_json')
                => self::schemaForUiType(UiTypeId::JsonDisplay->value),
            default
                => self::schemaForUiType(UiTypeId::StringInput->value),
        };
    }
}
