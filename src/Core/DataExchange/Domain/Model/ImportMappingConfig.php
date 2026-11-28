<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Value Object encapsulating configuration and column mappings for an import process.
 *
 * @package App\Core\DataExchange\Domain\Model
 */
final readonly class ImportMappingConfig
{
    public const string STRATEGY_INSERT_ALL = 'insert_all';
    public const string STRATEGY_SKIP_DUPLICATES = 'skip_duplicates';
    public const string STRATEGY_UPDATE_DUPLICATES = 'update_duplicates';

    public string $moduleName;
    /** @var array<string, string> */
    public array $fieldMappings;
    /** @var array<string, string> */
    public array $columnMapping;
    /** @var array<string, mixed> */
    public array $defaultValues;
    public string $deduplicationStrategy;
    public ?string $deduplicationField;
    public ?string $uniqueIdentifierField;
    public string $dateFormat;
    public bool $dryRun;
    public bool $isDryRun;
    public bool $isAsync;

    /**
     * ImportMappingConfig constructor.
     *
     * @param string                $moduleName            Target module machine name.
     * @param array<string, string> $columnMapping         Map of file column name to CRM field_key.
     * @param array<string, mixed>  $defaultValues         Default fallback values for unmapped fields.
     * @param string                $deduplicationStrategy Conflict resolution strategy.
     * @param string|null           $uniqueIdentifierField Unique CRM field key for matching duplicates.
     * @param string                $dateFormat            Incoming date format strategy.
     * @param array<string, mixed>|bool $isDryRun              Simulation flag or execution options.
     */
    public function __construct(
        string $moduleName = '',
        array $columnMapping = [],
        array $defaultValues = [],
        string $deduplicationStrategy = self::STRATEGY_INSERT_ALL,
        ?string $uniqueIdentifierField = null,
        string $dateFormat = 'auto',
        array|bool $isDryRun = false
    ) {
        $this->moduleName = $moduleName;
        $this->fieldMappings = $columnMapping;
        $this->columnMapping = $columnMapping;
        $this->defaultValues = $defaultValues;
        $this->deduplicationStrategy = $deduplicationStrategy;
        $this->deduplicationField = $uniqueIdentifierField;
        $this->uniqueIdentifierField = $uniqueIdentifierField;
        $this->dateFormat = $dateFormat;

        if (is_array($isDryRun)) {
            $dry = !empty($isDryRun['is_dry_run']) || !empty($isDryRun['dry_run']);
            $async = !empty($isDryRun['is_async']);
        } else {
            $dry = $isDryRun;
            $async = false;
        }

        $this->dryRun = $dry;
        $this->isDryRun = $dry;
        $this->isAsync = $async;
    }

    /**
     * Reconstitutes configuration from array.
     *
     * @param array<string, mixed> $data Raw input array.
     * @return self Value object.
     */
    public static function fromArray(array $data): self
    {
        $mappings = (array) ($data['column_mapping'] ?? ($data['field_mappings'] ?? []));
        $unique = null;
        if (!empty($data['unique_identifier_field'])) {
            $unique = (string) $data['unique_identifier_field'];
        } elseif (!empty($data['deduplication_field'])) {
            $unique = (string) $data['deduplication_field'];
        }

        $isDry = !empty($data['is_dry_run']) || !empty($data['dry_run']);

        return new self(
            moduleName:            (string) ($data['module_name'] ?? ''),
            columnMapping:         $mappings,
            defaultValues:         (array) ($data['default_values'] ?? []),
            deduplicationStrategy: (string) ($data['deduplication_strategy'] ?? self::STRATEGY_INSERT_ALL),
            uniqueIdentifierField: $unique,
            dateFormat:            (string) ($data['date_format'] ?? 'auto'),
            isDryRun:              ['is_dry_run' => $isDry, 'is_async' => (bool) ($data['is_async'] ?? false)]
        );
    }

    /**
     * Serializes configuration to array.
     *
     * @return array<string, mixed> Serialized data.
     */
    public function toArray(): array
    {
        return [
            'module_name'             => $this->moduleName,
            'field_mappings'          => $this->fieldMappings,
            'column_mapping'          => $this->columnMapping,
            'default_values'          => $this->defaultValues,
            'deduplication_strategy'  => $this->deduplicationStrategy,
            'deduplication_field'     => $this->deduplicationField,
            'unique_identifier_field' => $this->uniqueIdentifierField,
            'date_format'             => $this->dateFormat,
            'dry_run'                 => $this->dryRun,
            'is_dry_run'              => $this->isDryRun,
            'is_async'                => $this->isAsync,
        ];
    }
}
