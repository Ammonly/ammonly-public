<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Maps, validates, and normalizes incoming tabular import rows and suggests header-to-field mappings.
 *
 * @package App\Core\DataExchange\Domain\Service
 */
final readonly class ImportRowNormalizer
{
    private UiTypeImportValidator $validator;

    public function __construct(?UiTypeImportValidator $validator = null)
    {
        $this->validator = $validator ?? new UiTypeImportValidator();
    }

    /**
     * Validates and maps a single raw tabular row against writable target fields.
     *
     * @param array<string, string>        $fileRow
     * @param array<string, FieldMetadata> $fieldsByKey
     * @return array{data: array<string, mixed>, errors: list<string>}
     */
    public function normalizeRow(array $fileRow, ImportMappingConfig $config, array $fieldsByKey): array
    {
        $recordData = [];
        $rowErrors = [];

        foreach ($config->columnMapping as $fileCol => $targetKey) {
            if ($targetKey === '' || !isset($fieldsByKey[$targetKey])) {
                continue;
            }

            $fieldMeta = $fieldsByKey[$targetKey];
            $normResult = $this->validator->validateAndNormalize($fileRow[$fileCol] ?? '', $fieldMeta);
            if (!$normResult['valid']) {
                $rowErrors[] = sprintf('[%s]: %s', $fieldMeta->label, (string) $normResult['error']);
            } else {
                $recordData[$targetKey] = $normResult['value'];
            }
        }

        foreach ($fieldsByKey as $key => $field) {
            if ($field->isMandatory && (!isset($recordData[$key]) || $recordData[$key] === '')) {
                $rowErrors[] = sprintf('Required field [%s] is missing.', $field->label);
            }
        }

        return ['data' => $recordData, 'errors' => $rowErrors];
    }

    /**
     * Extracts the normalized deduplication lookup key for a processed record payload.
     *
     * @param array<string, mixed> $recordData
     */
    public function extractNormalizedUniqueKey(array $recordData, ImportMappingConfig $config): string
    {
        if ($config->uniqueIdentifierField === null || !isset($recordData[$config->uniqueIdentifierField])) {
            return '';
        }

        return strtolower(trim((string) $recordData[$config->uniqueIdentifierField]));
    }

    /**
     * Generates best-effort column-header-to-field-key mapping suggestions.
     *
     * @param list<string>        $fileHeaders
     * @param list<FieldMetadata> $fields
     * @return array<string, string>
     */
    public function suggestMapping(array $fileHeaders, array $fields): array
    {
        $mapping = [];
        $normalizedFields = [];

        foreach ($fields as $field) {
            $normalizedFields[$field->fieldKey] = $this->normalizeIdentifier($field->fieldKey);
            $normalizedFields[$field->fieldKey . '_lbl'] = $this->normalizeIdentifier($field->label);
        }

        foreach ($fileHeaders as $header) {
            $normHeader = $this->normalizeIdentifier($header);
            $bestMatch = '';

            foreach ($fields as $field) {
                if (
                    $normHeader === $normalizedFields[$field->fieldKey]
                    || $normHeader === $normalizedFields[$field->fieldKey . '_lbl']
                ) {
                    $bestMatch = $field->fieldKey;
                    break;
                }
            }

            $mapping[$header] = $bestMatch;
        }

        return $mapping;
    }

    private function normalizeIdentifier(string $val): string
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $val) ?? '');
    }
}
