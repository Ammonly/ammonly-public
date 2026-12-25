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

    public const string DECISION_UPDATE = 'update';
    public const string DECISION_SKIP = 'skip';
    public const string DECISION_CREATE = 'create';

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
    /** @var array<int, 'update'|'skip'|'create'> */
    public array $rowDecisions;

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
            $rawDecisions = is_array($isDryRun['row_decisions'] ?? null) ? $isDryRun['row_decisions'] : [];
        } else {
            $dry = $isDryRun;
            $async = false;
            $rawDecisions = [];
        }
        $this->rowDecisions = self::sanitizeRowDecisions($rawDecisions);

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
            isDryRun:              [
                'is_dry_run'    => $isDry,
                'is_async'      => (bool) ($data['is_async'] ?? false),
                'row_decisions' => is_array($data['row_decisions'] ?? null) ? $data['row_decisions'] : [],
            ]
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
            'row_decisions'           => $this->rowDecisions,
        ];
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return array<int, 'update'|'skip'|'create'>
     */
    public static function sanitizeRowDecisions(array $raw): array
    {
        $clean = [];
        foreach ($raw as $rowNum => $decision) {
            $idx = is_numeric($rowNum) ? (int) $rowNum : 0;
            $val = is_scalar($decision) ? strtolower(trim((string) $decision)) : '';
            if ($idx > 0 && in_array($val, [self::DECISION_UPDATE, self::DECISION_SKIP, self::DECISION_CREATE], true)) {
                /** @var 'update'|'skip'|'create' $val */
                $clean[$idx] = $val;
            }
        }

        return $clean;
    }
}
