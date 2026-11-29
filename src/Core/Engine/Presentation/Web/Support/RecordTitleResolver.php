<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\Support\FieldUiConfiguration;

/**
 * Record Title Resolver.
 *
 * Resolves user-friendly display labels and titles for records from FieldMetadata (`isTitle`,
 * `isSubtitle`, `isTitleField()`) and declarative bootstrap title fallbacks (`config/engine/field_icons.php`).
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final readonly class RecordTitleResolver
{
    /**
     * Resolves display title for the record based on FieldMetadata title flags and declarative fallbacks.
     *
     * @param array<FieldMetadata> $fields Field definitions.
     * @param array<string, mixed> $record Record data map.
     * @param int                  $id     Record primary key.
     * @return string Display title.
     */
    public function resolveTitle(array $fields, array $record, int $id): string
    {
        $metadataTitle = $this->resolveMetadataTitle($fields, $record);
        if ($metadataTitle !== null) {
            return $metadataTitle;
        }

        $explicitTitle = $this->resolveExplicitTitle($record);

        return $explicitTitle ?? $this->resolveFallbackTitle($record, $id);
    }

    /**
     * Resolves composite full name or configured primary title keys when FieldMetadata is absent.
     *
     * @param array<string, mixed> $record Record data map.
     * @return string|null Resolved explicit title or null.
     */
    public function resolveExplicitTitle(array $record): ?string
    {
        $first = (string) ($record['first_name'] ?? $record['firstname'] ?? '');
        $last = (string) ($record['last_name'] ?? $record['lastname'] ?? '');
        $fullName = trim($first . ' ' . $last);
        if ($fullName !== '' && $first !== '' && $last !== '') {
            return $fullName;
        }

        foreach ((new FieldUiConfiguration())->titleFieldKeys() as $key) {
            if (!empty($record[$key])) {
                return (string) $record[$key];
            }
        }

        return $fullName !== '' ? $fullName : null;
    }

    /**
     * Resolves fallback generic title fields or primary key ID fallback.
     *
     * @param array<string, mixed> $record Record data map.
     * @param int                  $id     Record primary key.
     * @return string Fallback title.
     */
    public function resolveFallbackTitle(array $record, int $id): string
    {
        foreach ((new FieldUiConfiguration())->titleFieldKeys() as $key) {
            if (!empty($record[$key])) {
                return (string) $record[$key];
            }
        }

        return '#' . $id;
    }

    /**
     * @param array<FieldMetadata> $fields
     * @param array<string, mixed> $record
     */
    private function resolveMetadataTitle(array $fields, array $record): ?string
    {
        if ($fields === []) {
            return null;
        }

        $subtitleVal = $this->extractSubtitle($fields, $record);
        $explicit = $this->findFirstMatchingFieldTitle($fields, $record, true, $subtitleVal);

        return $explicit ?? $this->findFirstMatchingFieldTitle(
            $fields,
            $record,
            false,
            trim((string) ($record['first_name'] ?? $record['firstname'] ?? ''))
        );
    }

    /**
     * @param array<FieldMetadata> $fields
     * @param array<string, mixed> $record
     */
    private function findFirstMatchingFieldTitle(
        array $fields,
        array $record,
        bool $explicitOnly,
        string $prefixName
    ): ?string {
        foreach ($fields as $field) {
            $matches = $explicitOnly ? $field->isTitle : $field->isTitleField();
            if ($matches && !empty($record[$field->fieldKey])) {
                $val = (string) $record[$field->fieldKey];

                return (in_array($field->fieldKey, ['last_name', 'lastname'], true) && $prefixName !== '')
                    ? trim($prefixName . ' ' . $val)
                    : $val;
            }
        }

        return null;
    }

    /**
     * @param array<FieldMetadata> $fields
     * @param array<string, mixed> $record
     */
    private function extractSubtitle(array $fields, array $record): string
    {
        foreach ($fields as $field) {
            if ($field->isSubtitle && !empty($record[$field->fieldKey])) {
                return trim((string) $record[$field->fieldKey]);
            }
        }

        return '';
    }
}
