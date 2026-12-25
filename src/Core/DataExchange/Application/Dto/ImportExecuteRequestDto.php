<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Model\ImportMappingConfig;
use Yiisoft\Hydrator\Attribute\Parameter\Data;
use Yiisoft\Hydrator\Attribute\Parameter\Trim;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated request DTO for `POST /api/v1/engine/{module}/import/execute`.
 *
 * @package App\Core\DataExchange\Application\Dto
 */
final readonly class ImportExecuteRequestDto
{
    /**
     * @param array<int|string, mixed> $columnMapping
     */
    public function __construct(
        #[Trim]
        #[Required(message: 'Valid file_path is required.')]
        #[Length(min: 1, max: 500, lessThanMinMessage: 'Valid file_path is required.')]
        #[Data('file_path')]
        public string $filePath = '',
        #[Data('column_mapping')]
        public array $columnMapping = [],
        #[Trim]
        #[In([
            ImportMappingConfig::STRATEGY_INSERT_ALL,
            ImportMappingConfig::STRATEGY_SKIP_DUPLICATES,
            ImportMappingConfig::STRATEGY_UPDATE_DUPLICATES,
        ])]
        #[Data('deduplication_strategy')]
        public string $deduplicationStrategy = ImportMappingConfig::STRATEGY_SKIP_DUPLICATES,
        #[Trim]
        #[Length(max: 64, skipOnEmpty: true)]
        #[Regex(pattern: '/^\w{1,64}$/', skipOnEmpty: true)]
        #[Data('unique_field')]
        public ?string $uniqueField = null,
        #[Data('is_dry_run')]
        public bool|int|string $isDryRun = false,
        #[Data('row_decisions')]
        public array $rowDecisions = [],
    ) {
    }

    public function toImportMappingConfig(string $moduleName = ''): ImportMappingConfig
    {
        /** @var array<string, string> $mapping */
        $mapping = [];
        foreach ($this->columnMapping as $sourceCol => $targetField) {
            if (is_scalar($targetField)) {
                $mapping[(string) $sourceCol] = trim((string) $targetField);
            }
        }

        $unique = $this->uniqueField !== null && trim($this->uniqueField) !== ''
            ? trim($this->uniqueField)
            : null;

        return new ImportMappingConfig(
            moduleName: $moduleName,
            columnMapping: $mapping,
            deduplicationStrategy: $this->deduplicationStrategy,
            uniqueIdentifierField: $unique,
            isDryRun: [
                'is_dry_run'    => (bool) filter_var($this->isDryRun, FILTER_VALIDATE_BOOLEAN),
                'row_decisions' => $this->rowDecisions,
            ],
        );
    }
}
