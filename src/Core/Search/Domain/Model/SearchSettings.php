<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * User Search Settings Value Object.
 *
 * Stores user preferences regarding active modules, searchable fields, and default search mode.
 *
 * @package App\Core\Search\Domain\Model
 */
final readonly class SearchSettings implements JsonSerializable
{
    /**
     * SearchSettings constructor.
     *
     * @param list<string>                 $enabledModules   List of module names included in search.
     * @param array<string, list<string>>  $searchableFields Map of moduleName => list of fieldKeys.
     * @param SearchMode                   $defaultMode      Default execution mode.
     * @param int                          $limitPerModule   Default result count limit per module.
     */
    public function __construct(
        public array $enabledModules = [],
        public array $searchableFields = [],
        public SearchMode $defaultMode = SearchMode::SMART,
        public int $limitPerModule = SearchQuery::DEFAULT_LIMIT_PER_MODULE
    ) {
    }

    /**
     * Creates instance from raw associative array.
     *
     * @param array<string, mixed> $data Configuration data.
     * @return self Resolved settings instance.
     */
    public static function fromArray(array $data): self
    {
        $enabled = [];
        if (isset($data['enabled_modules']) && is_array($data['enabled_modules'])) {
            $enabled = array_values(array_map('strval', $data['enabled_modules']));
        }

        $fields = [];
        if (isset($data['searchable_fields']) && is_array($data['searchable_fields'])) {
            foreach ($data['searchable_fields'] as $mod => $fList) {
                if (is_array($fList)) {
                    $fields[(string) $mod] = array_values(array_map('strval', $fList));
                }
            }
        }

        $modeVal = (string) ($data['default_mode'] ?? SearchMode::SMART->value);
        $mode = SearchMode::tryFrom($modeVal) ?? SearchMode::SMART;

        $limit = isset($data['limit_per_module'])
            ? max(1, min(SearchQuery::MAX_LIMIT_PER_MODULE, (int) $data['limit_per_module']))
            : SearchQuery::DEFAULT_LIMIT_PER_MODULE;

        return new self($enabled, $fields, $mode, $limit);
    }

    /**
     * Serializes settings to array.
     *
     * @return array<string, mixed> Serialized configuration.
     */
    public function jsonSerialize(): array
    {
        return [
            'enabled_modules'   => $this->enabledModules,
            'searchable_fields' => $this->searchableFields,
            'default_mode'      => $this->defaultMode->value,
            'limit_per_module'  => $this->limitPerModule,
        ];
    }
}
