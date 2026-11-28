<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Polymorphic Multi-Target Relation UiType Transformer.
 *
 * Handles UiType: relation_polymorphic (ID: 7008).
 * Strictly validates module identifiers and positive record IDs (`module_name:record_id`).
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class PolymorphicRelationTransformer implements UiTypeTransformerInterface
{
    private const string MODULE_PATTERN = '/^[\w-]{1,64}$/D';
    private const string PAIR_PATTERN = '/^[\w-]{1,64}:[1-9]\d*$/D';
    private const string POSITIVE_INT_PATTERN = '/^[1-9]\d*$/D';

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'relation_polymorphic';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        if (is_array($rawValue)) {
            $parsed = self::parseArray($rawValue);

            return $parsed !== null ? "{$parsed['module']}:{$parsed['id']}" : '';
        }

        return (string) $rawValue;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        if (is_array($inputValue)) {
            $parsed = self::parseArray($inputValue);

            return $parsed !== null ? "{$parsed['module']}:{$parsed['id']}" : null;
        }

        return $this->normalizeStringWriteValue(trim((string) $inputValue));
    }

    private function normalizeStringWriteValue(string $strVal): string|int|null
    {
        if ($strVal === '') {
            return null;
        }
        if (preg_match(self::PAIR_PATTERN, $strVal) === 1) {
            return $strVal;
        }

        return preg_match(self::POSITIVE_INT_PATTERN, $strVal) === 1 ? (int) $strVal : null;
    }

    /**
     * Parses raw polymorphic relation value into validated module and positive id components.
     *
     * @param mixed $value Raw database or form value.
     * @return array{module: string, id: int}|null Parsed components or null.
     */
    public static function parse(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            return self::parseArray($value);
        }

        return (is_string($value) || is_numeric($value)) ? self::parseString(trim((string) $value)) : null;
    }

    /**
     * @param array<mixed, mixed> $value
     * @return array{module: string, id: int}|null
     */
    private static function parseArray(array $value): ?array
    {
        $rawMod = $value['module'] ?? null;
        $rawId = $value['id'] ?? null;
        if (!is_string($rawMod)) {
            return null;
        }

        $mod = trim($rawMod);
        $id = is_int($rawId) || (is_string($rawId) && preg_match(self::POSITIVE_INT_PATTERN, trim($rawId)) === 1)
            ? (int) $rawId
            : 0;

        if ($id <= 0 || preg_match(self::MODULE_PATTERN, $mod) !== 1) {
            return null;
        }

        return ['module' => $mod, 'id' => $id];
    }

    /** @return array{module: string, id: int}|null */
    private static function parseString(string $str): ?array
    {
        if (preg_match(self::PAIR_PATTERN, $str) !== 1) {
            return null;
        }

        [$mod, $idPart] = explode(':', $str, 2);

        return ['module' => $mod, 'id' => (int) $idPart];
    }
}
