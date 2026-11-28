<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Domain Value Object representing full declarative manifest of an installable domain module.
 *
 * @package App\Core\Engine\Domain\Installer
 */
final readonly class ModuleManifest
{
    /**
     * ModuleManifest constructor.
     *
     * @param string                     $name                    Unique programmatic name (e.g. 'companies').
     * @param string                     $label                   Default human-readable label.
     * @param string                     $routeUrl                Front-controller route path.
     * @param string                     $type                    Module type ('crud', 'dynamic', 'log').
     * @param string|null                $tableName               Physical storage table name.
     * @param string|null                $tableAlias              SQL query correlation alias.
     * @param string                     $primaryKey              Primary key column name (default 'id').
     * @param string|null                $iconClass               Bootstrap/Tabler icon class.
     * @param string                     $version                 Semantic version.
     * @param list<array<string, mixed>> $sections                Declarative UI sections array.
     * @param list<array<string, mixed>> $fields                  Declarative field definitions array.
     * @param list<array<string, mixed>> $picklists               Associated picklists and values.
     * @param array<string, mixed>       $options                 Optional flags (e.g. has_grid, has_kanban).
     * @param list<array<string, mixed>> $widgets                 Declarative layout widgets to provision.
     * @param array<string, mixed>       $requirements            Preflight requirements (min_php, allow_downgrade).
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $routeUrl,
        public string $type = 'crud',
        public ?string $tableName = null,
        public ?string $tableAlias = null,
        public string $primaryKey = 'id',
        public ?string $iconClass = null,
        public string $version = '1.0.0',
        public array $sections = [],
        public array $fields = [],
        public array $picklists = [],
        public array $options = [],
        public array $widgets = [],
        public array $requirements = [],
    ) {
    }
}
