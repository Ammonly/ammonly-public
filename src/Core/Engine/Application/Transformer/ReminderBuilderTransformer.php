<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Reminder Builder UiType Transformer.
 *
 * Handles UiType: reminder_builder.
 * Read: converts raw database JSON value to a normalized JSON string.
 * Write: validates and serializes reminder rules into valid JSON array string.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class ReminderBuilderTransformer implements UiTypeTransformerInterface
{
    /** Supported reminder types. */
    public const array VALID_TYPES = ['notification', 'email'];

    /** Supported reminder units. */
    public const array VALID_UNITS = ['min', 'hours', 'days', 'weeks'];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'reminder_builder';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        $parsed = self::parseReminders($rawValue);
        if ($parsed === []) {
            return '[]';
        }

        $encoded = json_encode($parsed, JSON_UNESCAPED_UNICODE);
        return $encoded !== false ? $encoded : '[]';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        if ($inputValue === null || $inputValue === '' || $inputValue === '[]') {
            return null;
        }

        $filtered = self::parseReminders($inputValue);
        if ($filtered === []) {
            return null;
        }

        $encoded = json_encode($filtered, JSON_UNESCAPED_UNICODE);
        return $encoded !== false ? $encoded : null;
    }

    /**
     * Parses and sanitizes array of reminder items from string or array.
     *
     * @param mixed $raw Raw input value (JSON string or array).
     * @return array<int, array{type: string, value: int, unit: string}> Valid reminder items.
     */
    public static function parseReminders(mixed $raw): array
    {
        $items = self::decodeItems($raw);
        $result = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $result[] = self::sanitizeItem($item);
            }
        }

        return $result;
    }

    /**
     * Decodes raw input into list of raw reminder items or empty array.
     *
     * @return array<mixed>
     */
    private static function decodeItems(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '' && $raw !== '[]') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * Sanitizes single reminder item values against supported types and units.
     *
     * @param array<string, mixed> $item
     * @return array{type: string, value: int, unit: string}
     */
    private static function sanitizeItem(array $item): array
    {
        $type = isset($item['type']) && in_array((string) $item['type'], self::VALID_TYPES, true)
            ? (string) $item['type']
            : 'notification';

        $value = isset($item['value']) ? max(1, (int) $item['value']) : 10;

        $unit = isset($item['unit']) && in_array((string) $item['unit'], self::VALID_UNITS, true)
            ? (string) $item['unit']
            : 'min';

        return [
            'type'  => $type,
            'value' => $value,
            'unit'  => $unit,
        ];
    }
}
