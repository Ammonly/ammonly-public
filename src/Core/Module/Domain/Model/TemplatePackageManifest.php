<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\TemplatePackageManifestInterface;

/**
 * Immutable value object representing a template/theme record package for `view_templates` (#1080).
 */
final readonly class TemplatePackageManifest implements TemplatePackageManifestInterface
{
    /**
     * @param string $name Unique package key (e.g. 'layout_tabler', 'template_storefront_pro').
     * @param string $label Human-readable package label.
     * @param string $themeName Internal theme identifier.
     * @param string $version Semantic version.
     * @param array{css?: list<string>, js?: list<string>} $assets Assets bundle.
     * @param list<string> $regions Available layout widget regions.
     * @param list<array{id?: int, theme_name?: string, position_code: string, display_name?: string}> $positions
     * @param list<array{
     *     id?: int, position_id: int, block_class: string, sort_order?: int, is_active?: int
     * }> $assignments
     * @param list<array<string, mixed>> $viewTemplates Concrete view template records for #1080.
     * @param list<string> $dependencies Required extensions.
     * @param list<string> $allowedProfiles Allowed profiles.
     */
    public function __construct(
        private string $name,
        private string $label,
        private string $themeName,
        private string $version = '1.0.0',
        private array $assets = [],
        private array $regions = [],
        private array $positions = [],
        private array $assignments = [],
        private array $viewTemplates = [],
        private array $dependencies = [],
        private array $allowedProfiles = [],
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getType(): string
    {
        return 'template';
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getDependencies(): array
    {
        return $this->dependencies;
    }

    public function getAllowedProfiles(): array
    {
        return $this->allowedProfiles;
    }

    public function getThemeName(): string
    {
        return $this->themeName;
    }

    public function getAssets(): array
    {
        return $this->assets;
    }

    public function getRegions(): array
    {
        return $this->regions;
    }

    public function getPositions(): array
    {
        return $this->positions;
    }

    public function getAssignments(): array
    {
        return $this->assignments;
    }

    public function getViewTemplates(): array
    {
        return $this->viewTemplates;
    }
}
