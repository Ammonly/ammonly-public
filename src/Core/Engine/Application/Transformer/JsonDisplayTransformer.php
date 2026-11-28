<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * JSON Viewer UiType Transformer.
 *
 * Handles UiType: json_display.
 * Read: decodes and formats JSON string or array for display.
 * Write: encodes parsed PHP arrays to JSON and validates raw JSON strings.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class JsonDisplayTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'json_display';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        if (is_array($rawValue)) {
            $encoded = json_encode($rawValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded !== false ? $encoded : '[]';
        }

        $raw = (string) $rawValue;
        $decoded = json_decode($raw, true);
        $pretty = (json_last_error() === JSON_ERROR_NONE && is_array($decoded))
            ? json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : false;

        return $pretty !== false ? $pretty : $raw;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if (is_array($inputValue)) {
            $encoded = json_encode($inputValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded !== false ? $encoded : null;
        }

        if (!is_scalar($inputValue) || $inputValue === '') {
            return null;
        }

        $raw = (string) $inputValue;
        json_decode($raw);

        return json_last_error() === JSON_ERROR_NONE ? $raw : null;
    }
}
