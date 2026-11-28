<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use JsonSerializable;

/**
 * Search Result Value Object.
 *
 * Represents an individual matched record in global search, enforcing fail-closed redaction
 * of title, snippet, URL, and field values whenever a result is marked inaccessible.
 *
 * @package App\Core\Search\Domain\Model
 */
final readonly class SearchResult implements JsonSerializable
{
    public string $title;
    public string $matchedField;
    public string $matchedFieldLabel;
    public string $snippet;
    public string $url;

    /** @var list<array{key: string, label: string, value: string, uitype: string, matched: bool}> */
    public array $fields;

    /**
     * @param list<array{key: string, label: string, value: string, uitype: string, matched: bool}> $fields
     */
    public function __construct(
        public int $id,
        public string $moduleName,
        public string $moduleLabel,
        public string $iconClass,
        string $title,
        string $matchedField,
        string $matchedFieldLabel,
        string $snippet,
        string $url,
        public float $score = 1.0,
        public ?string $updatedAt = null,
        public bool $isAssigned = false,
        public bool $isAccessible = true,
        array $fields = []
    ) {
        $this->title = $this->isAccessible ? $title : sprintf('#%d', $this->id);
        $this->matchedField = $this->isAccessible ? $matchedField : '';
        $this->matchedFieldLabel = $this->isAccessible ? $matchedFieldLabel : '';
        $this->snippet = $this->isAccessible ? $snippet : '';
        $this->url = $this->isAccessible ? $url : '';
        $this->fields = $this->isAccessible ? $fields : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id'                  => $this->id,
            'module_name'         => $this->moduleName,
            'module_label'        => $this->moduleLabel,
            'icon_class'          => $this->iconClass,
            'title'               => $this->title,
            'matched_field'       => $this->matchedField,
            'matched_field_label' => $this->matchedFieldLabel,
            'snippet'             => $this->snippet,
            'url'                 => $this->url,
            'score'               => $this->score,
            'updated_at'          => $this->updatedAt,
            'is_assigned'         => $this->isAssigned,
            'is_accessible'       => $this->isAccessible,
            'fields'              => $this->fields,
        ];
    }
}
