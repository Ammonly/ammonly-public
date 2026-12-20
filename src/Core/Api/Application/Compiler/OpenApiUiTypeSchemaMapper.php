<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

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
            'id'             => self::schemaForUiType(2001),
            'special_access' => self::schemaForUiType(6010),
            'created_at'     => self::schemaForUiType(4002),
            'updated_at'     => self::schemaForUiType(4002),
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
        return match (true) {
            $uiTypeId === 1003
                => ['type' => ['string', 'null'], 'format' => 'email'],
            $uiTypeId === 1007
                => ['type' => ['string', 'null'], 'format' => 'uri'],
            $uiTypeId === 1008 || $uiTypeId === 1030
                => ['type' => ['string', 'null'], 'format' => 'password'],
            $uiTypeId === 2001
                => ['type' => ['integer', 'null']],
            ($uiTypeId >= 2002 && $uiTypeId <= 2005) || ($uiTypeId >= 3001 && $uiTypeId <= 3999)
                => ['type' => ['number', 'null']],
            $uiTypeId === 4001
                => ['type' => ['string', 'null'], 'format' => 'date'],
            $uiTypeId === 4002 || $uiTypeId === 8004
                => ['type' => ['string', 'null'], 'format' => 'date-time'],
            $uiTypeId >= 5001 && $uiTypeId <= 5004
                => ['type' => ['boolean', 'null']],
            $uiTypeId === 6010 || $uiTypeId === 9001
                || ($uiTypeId >= 7001 && $uiTypeId <= 7005) || $uiTypeId === 7007
                => ['type' => ['integer', 'null']],
            in_array($uiTypeId, [6003, 6007, 6009, 6015, 7006, 7009, 8003], true)
                => ['type' => ['array', 'object', 'null']],
            $uiTypeId === 8002
                => ['type' => ['object', 'array', 'null']],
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
                => self::schemaForUiType(2001),
            str_starts_with($key, 'is_')
                || str_starts_with($key, 'has_')
                || str_starts_with($key, 'require_')
                || str_starts_with($key, 'requires_')
                => self::schemaForUiType(5001),
            $key === 'email' || str_ends_with($key, '_email')
                => self::schemaForUiType(1003),
            str_ends_with($key, '_date')
                => self::schemaForUiType(4001),
            str_ends_with($key, '_at') || str_ends_with($key, '_until')
                => self::schemaForUiType(4002),
            in_array($key, $numKeys, true)
                || str_ends_with($key, '_amount')
                || str_ends_with($key, '_total')
                || str_ends_with($key, '_price')
                || str_ends_with($key, '_rate')
                => self::schemaForUiType(2002),
            str_ends_with($key, '_json')
                => self::schemaForUiType(8002),
            default
                => self::schemaForUiType(1001),
        };
    }
}
