<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Tags UiType Transformer (UiType 6013: tags).
 *
 * Read: normalizes JSON-encoded or comma-delimited tag strings into a clean comma-separated list.
 * Write: sanitizes, trims, and deduplicates user-supplied tags into a searchable comma-separated string.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class TagsTransformer implements UiTypeTransformerInterface
{
    private const int MAX_TAG_LENGTH = 64;

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, ['tags', 'tag_input', '6013'], true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '' || $rawValue === '[]') {
            return '';
        }

        $tags = $this->parseTagList($rawValue);
        return implode(', ', $tags);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        if ($inputValue === null || $inputValue === '' || $inputValue === [] || $inputValue === '[]') {
            return null;
        }

        $tags = $this->parseTagList($inputValue);
        if ($tags === []) {
            return null;
        }

        return implode(', ', $tags);
    }

    /**
     * Static helper for parsing mixed input into unique normalized tag labels.
     *
     * @param mixed $input Raw tag input.
     * @return list<string> Unique normalized tag labels.
     */
    public static function parseList(mixed $input): array
    {
        return (new self())->parseTagList($input);
    }

    /**
     * Parses mixed input (array, JSON array string, or comma/semicolon-separated string) into normalized tags.
     *
     * @param mixed $input Raw tag input.
     * @return list<string> Unique normalized tag labels.
     */
    public function parseTagList(mixed $input): array
    {
        $rawTokens = $this->extractRawTokens($input);
        $unique = [];
        $result = [];

        foreach ($rawTokens as $token) {
            $cleaned = $this->sanitizeTag($token);
            if ($cleaned === null) {
                continue;
            }
            $lowerKey = mb_strtolower($cleaned, 'UTF-8');
            if (!isset($unique[$lowerKey])) {
                $unique[$lowerKey] = true;
                $result[] = $cleaned;
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function extractRawTokens(mixed $input): array
    {
        if (is_array($input)) {
            return $this->extractScalarStrings($input);
        }

        $trimmed = is_string($input) ? trim($input) : '';
        if ($trimmed === '') {
            return [];
        }

        return $this->splitStringTokens($trimmed);
    }

    /**
     * @param array<mixed> $input
     * @return list<string>
     */
    private function extractScalarStrings(array $input): array
    {
        $items = [];
        foreach ($input as $item) {
            if (is_scalar($item)) {
                $items[] = (string) $item;
            }
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function splitStringTokens(string $trimmed): array
    {
        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                return $this->extractScalarStrings($decoded);
            }
        }

        $parts = preg_split('/[,;]+/', $trimmed);
        return $parts !== false ? $parts : [];
    }

    private function sanitizeTag(string $raw): ?string
    {
        $clean = trim(strip_tags($raw));
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);
        if ($clean === '') {
            return null;
        }

        if (mb_strlen($clean, 'UTF-8') > self::MAX_TAG_LENGTH) {
            $clean = mb_substr($clean, 0, self::MAX_TAG_LENGTH, 'UTF-8');
        }

        return $clean;
    }
}
