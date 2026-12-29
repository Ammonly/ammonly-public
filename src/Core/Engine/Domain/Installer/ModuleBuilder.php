<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Fluent builder for constructing immutable ModuleManifest value objects.
 *
 * @package App\Core\Engine\Domain\Installer
 */
final class ModuleBuilder
{
    private string $label;
    private string $routeUrl;
    private string $type = 'crud';
    private ?string $tableName = null;
    private ?string $tableAlias = null;
    private string $primaryKey = 'id';
    private ?string $iconClass = null;
    private string $version = '1.0.0';

    /** @var list<array<string, mixed>> */
    private array $sections = [];

    /** @var list<array<string, mixed>> */
    private array $fields = [];

    /** @var list<array<string, mixed>> */
    private array $picklists = [];

    /** @var array<string, mixed> */
    private array $options = [];

    /**
     * ModuleBuilder constructor.
     *
     * @param string $name Unique programmatic module name.
     */
    public function __construct(
        private readonly string $name,
    ) {
        $this->label = ucfirst($name);
        $this->routeUrl = '/' . str_replace('_', '-', $name);
    }

    /**
     * Creates a new builder instance for a specified module name.
     */
    public static function forModule(string $name): self
    {
        return new self($name);
    }

    /**
     * Sets module display label.
     */
    public function withLabel(string $label): self
    {
        $this->label = $label;
        return $this;
    }

    /**
     * Sets front-controller route URL.
     */
    public function withRouteUrl(string $routeUrl): self
    {
        $this->routeUrl = $routeUrl;
        return $this;
    }

    /**
     * Sets module type.
     */
    public function withType(string $type): self
    {
        $this->type = $type;
        return $this;
    }

    /**
     * Configures physical database storage table and alias.
     */
    public function withTable(string $tableName, ?string $tableAlias = null, string $primaryKey = 'id'): self
    {
        $this->tableName = $tableName;
        if ($tableAlias !== null) {
            $this->tableAlias = $tableAlias;
        } else {
            $prefix = TierRegistry::extractTablePrefix($tableName);
            $rest = $prefix !== null ? substr($tableName, strlen($prefix)) : $tableName;
            $base = str_starts_with($rest, 'mod_') ? substr($rest, 4) : $rest;
            $this->tableAlias = (string) preg_replace('/^([a-z0-9]{1,3}).*$/i', '$1', $base);
        }
        $this->primaryKey = $primaryKey;
        return $this;
    }

    /**
     * Sets module navigation icon class.
     */
    public function withIcon(string $iconClass): self
    {
        $this->iconClass = $iconClass;
        return $this;
    }

    /**
     * Sets module semantic version.
     */
    public function withVersion(string $version): self
    {
        $this->version = $version;
        return $this;
    }

    /**
     * Sets preferred module ID for system partition (1..999).
     */
    public function withPreferredId(int $preferredId): self
    {
        $this->options['preferred_id'] = $preferredId;
        return $this;
    }

    /**
     * Adds an arbitrary configuration option flag.
     */
    public function withOption(string $key, mixed $value): self
    {
        $this->options[$key] = $value;
        return $this;
    }

    /**
     * Appends a declarative section definition.
     */
    public function addSection(
        string $name,
        string $label,
        int $sortOrder = 10,
        ?string $iconClass = null,
    ): self {
        $this->sections[] = [
            'name' => $name,
            'label' => $label,
            'sort_order' => $sortOrder,
            'icon_class' => $iconClass,
        ];
        return $this;
    }

    /**
     * Appends a declarative field definition.
     *
     * @param array<string, mixed> $options
     */
    public function addField(
        string $fieldKey,
        string $label,
        int $uitypeId,
        array $options = [],
    ): self {
        $sec = $options['section'] ?? ($options['section_name'] ?? null);
        $this->fields[] = array_merge([
            'field_key' => $fieldKey,
            'label' => $label,
            'uitype_id' => $uitypeId,
            'column_expression' => $options['column_expression'] ?? $fieldKey,
            'sort_order' => $options['sort_order'] ?? (count($this->fields) + 1) * 10,
            'is_mandatory' => $options['is_mandatory'] ?? 0,
            'is_sortable' => $options['is_sortable'] ?? 1,
            'is_filterable' => $options['is_filterable'] ?? 1,
            'is_unique' => $options['is_unique'] ?? 0,
            'is_system' => $options['is_system'] ?? 0,
            'section' => $sec,
        ], $options);

        return $this;
    }

    /**
     * Appends an associated picklist definition.
     *
     * @param list<array<string, mixed>> $values
     */
    public function addPicklist(string $name, string $label, array $values = []): self
    {
        $this->picklists[] = [
            'name' => $name,
            'label' => $label,
            'values' => $values,
        ];
        return $this;
    }

    /**
     * Compiles configured state into an immutable ModuleManifest.
     */
    public function build(): ModuleManifest
    {
        return new ModuleManifest(
            name: $this->name,
            label: $this->label,
            routeUrl: $this->routeUrl,
            type: $this->type,
            tableName: $this->tableName,
            tableAlias: $this->tableAlias,
            primaryKey: $this->primaryKey,
            iconClass: $this->iconClass,
            version: $this->version,
            sections: $this->sections,
            fields: $this->fields,
            picklists: $this->picklists,
            options: $this->options,
        );
    }
}
