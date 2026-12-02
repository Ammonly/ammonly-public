<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Search\Domain\Model\SearchQuery;
use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Integer;

/**
 * Validated DTO for incoming search settings mutation requests.
 *
 * @package App\Core\Search\Application\Dto
 */
final readonly class SaveSearchSettingsDto
{
    private const string MODULE_PATTERN = '/^[a-z0-9_]{1,64}$/';
    private const string FIELD_PATTERN = '/^\w{1,64}$/';
    private const int MAX_FIELDS_PER_MODULE = 100;

    /**
     * @param array<int|string, mixed> $enabled_modules
     * @param array<int|string, mixed> $searchable_fields
     */
    public function __construct(
        #[Count(max: 200)]
        #[Callback(method: 'validateEnabledModules')]
        public array $enabled_modules = [],
        #[Count(max: 200)]
        #[Callback(method: 'validateSearchableFields')]
        public array $searchable_fields = [],
        #[In(
            [
                'smart', 'words_and', 'words_or', 'exact_phrase', 'partial',
                'exact', 'prefix', 'all', 'all_words', 'any', 'any_word',
            ],
            message: 'Invalid search mode.'
        )]
        public string $default_mode = 'smart',
        #[Integer(min: 1, max: SearchQuery::MAX_LIMIT_PER_MODULE)]
        public int $limit_per_module = SearchQuery::DEFAULT_LIMIT_PER_MODULE,
    ) {
    }

    public function validateEnabledModules(): Result
    {
        $result = new Result();
        foreach ($this->enabled_modules as $moduleName) {
            if (!is_string($moduleName) || preg_match(self::MODULE_PATTERN, $moduleName) !== 1) {
                $result->addError('Each enabled module must be a valid module identifier.');
                break;
            }
        }

        return $result;
    }

    public function validateSearchableFields(): Result
    {
        $result = new Result();
        foreach ($this->searchable_fields as $moduleName => $fields) {
            if (!$this->isValidModuleFieldsEntry($moduleName, $fields)) {
                $result->addError('Searchable fields map must contain valid module and field identifiers.');
                break;
            }
        }

        return $result;
    }

    private function isValidModuleFieldsEntry(int|string $moduleName, mixed $fields): bool
    {
        if (
            !is_string($moduleName)
            || preg_match(self::MODULE_PATTERN, $moduleName) !== 1
            || !is_array($fields)
            || count($fields) > self::MAX_FIELDS_PER_MODULE
        ) {
            return false;
        }
        foreach ($fields as $fieldKey) {
            if (!is_string($fieldKey) || preg_match(self::FIELD_PATTERN, $fieldKey) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'enabled_modules'   => $this->enabled_modules,
            'searchable_fields' => $this->searchable_fields,
            'default_mode'      => $this->default_mode,
            'limit_per_module'  => $this->limit_per_module,
        ];
    }
}
