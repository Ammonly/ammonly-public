<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordWidget\Domain\Model\RecordModuleLayoutConfig;

/**
 * Immutable resolved state of the active single-record view and switcher options.
 *
 * @package App\Core\RecordView\Domain\Model
 */
final readonly class ResolvedRecordViewState
{
    /**
     * @param list<RecordViewDefinition> $availableViews
     * @param array<int, mixed>          $filteredSections
     * @param array<string, mixed>       $customContext
     * @param list<string>               $stylesheets
     * @param list<string>               $scripts
     */
    public function __construct(
        public RecordViewDefinition $activeView,
        public array $availableViews,
        public array $filteredSections,
        public RecordModuleLayoutConfig $widgetsConfig,
        public ?string $customTemplate = null,
        public array $customContext = [],
        public array $stylesheets = [],
        public array $scripts = [],
    ) {
    }

    public function hasMultipleViews(): bool
    {
        return count($this->availableViews) > 1;
    }

    public function isCustomWorkspace(): bool
    {
        return $this->customTemplate !== null && $this->customTemplate !== '';
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function withCustomContext(array $extra): self
    {
        return new self(
            activeView: $this->activeView,
            availableViews: $this->availableViews,
            filteredSections: $this->filteredSections,
            widgetsConfig: $this->widgetsConfig,
            customTemplate: $this->customTemplate,
            customContext: array_merge($this->customContext, $extra),
            stylesheets: $this->stylesheets,
            scripts: $this->scripts,
        );
    }

    /**
     * Builds Twig-ready switcher metadata array.
     *
     * @return list<array<string, mixed>>
     */
    public function toSwitcherItems(): array
    {
        $items = [];
        foreach ($this->availableViews as $view) {
            $items[] = $view->toSwitcherItem($view->slug === $this->activeView->slug);
        }

        return $items;
    }

    /**
     * Exports resolved state keys ready to merge into `detail.twig` view context.
     *
     * @return array<string, mixed>
     */
    public function toTwigViewVariables(): array
    {
        return array_merge($this->customContext, [
            'sections'                  => $this->filteredSections,
            'visible_relation_keys'     => $this->activeView->getVisibleRelations() ?? [],
            'record_widgets_config'     => $this->widgetsConfig,
            'active_record_view'        => $this->activeView,
            'active_record_view_slug'   => $this->activeView->slug,
            'record_views'              => $this->toSwitcherItems(),
            'has_record_view_switcher'  => $this->hasMultipleViews(),
            'is_custom_record_view'     => $this->isCustomWorkspace(),
            'custom_record_view_tpl'    => $this->customTemplate,
            'record_view_stylesheets'   => $this->stylesheets,
            'record_view_scripts'       => $this->scripts,
        ]);
    }
}
