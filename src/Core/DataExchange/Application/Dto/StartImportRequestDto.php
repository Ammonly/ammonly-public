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
 * Validated request DTO for `POST /htmx/engine/{module}/import-start`.
 *
 * @package App\Core\DataExchange\Application\Dto
 */
final readonly class StartImportRequestDto
{
    /**
     * @param array<int|string, mixed> $mapping
     */
    public function __construct(
        #[Trim]
        #[Required(message: 'Valid temp_file_path is required.')]
        #[Length(min: 1, max: 500, lessThanMinMessage: 'Valid temp_file_path is required.')]
        #[Data('temp_file_path')]
        public string $tempFilePath = '',
        public array $mapping = [],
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
        #[Data('unique_identifier_field')]
        public ?string $uniqueIdentifierField = null,
        #[Data('is_dry_run')]
        public bool|int|string $isDryRun = false,
        #[Data('row_decisions')]
        public array $rowDecisions = [],
    ) {
    }

    public function toImportMappingConfig(string $moduleName = ''): ImportMappingConfig
    {
        /** @var array<string, string> $cleanMapping */
        $cleanMapping = [];
        foreach ($this->mapping as $sourceCol => $targetField) {
            if (is_scalar($targetField)) {
                $cleanMapping[(string) $sourceCol] = trim((string) $targetField);
            }
        }

        $unique = $this->uniqueIdentifierField !== null && trim($this->uniqueIdentifierField) !== ''
            ? trim($this->uniqueIdentifierField)
            : null;

        return new ImportMappingConfig(
            moduleName: $moduleName,
            columnMapping: $cleanMapping,
            deduplicationStrategy: $this->deduplicationStrategy,
            uniqueIdentifierField: $unique,
            isDryRun: [
                'is_dry_run'    => (bool) filter_var($this->isDryRun, FILTER_VALIDATE_BOOLEAN),
                'row_decisions' => $this->rowDecisions,
            ],
        );
    }
}
