<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Frontend Libraries Catalog Loader.
 *
 * Provides metadata for all locally bundled frontend libraries and visual assets.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
final class FrontendLibrariesLoader
{
    private const string LICENSE_APACHE_2 = 'Apache-2.0';

    /**
     * Predefined catalog of bundled frontend libraries, components, and assets.
     *
     * @var array<int, array<string, string>>
     */
    private const array FRONTEND_LIBRARIES = [
        [
            'name'        => 'tabler/tabler',
            'version'     => '1.8.4',
            'license'     => 'MIT',
            'type'        => 'frontend-ui',
            'category'    => 'frontend',
            'description' => 'Open-source HTML dashboard UI kit and responsive layout component library.',
            'homepage'    => 'https://tabler.io',
        ],
        [
            'name'        => 'twbs/bootstrap',
            'version'     => '5.3.9',
            'license'     => 'MIT',
            'type'        => 'frontend-framework',
            'category'    => 'frontend',
            'description' => 'Core responsive CSS grid layout, utilities, and foundational JavaScript UI components.',
            'homepage'    => 'https://getbootstrap.com',
        ],
        [
            'name'        => 'twbs/bootstrap-icons',
            'version'     => '1.13.2',
            'license'     => 'MIT',
            'type'        => 'frontend-icons',
            'category'    => 'frontend',
            'description' => 'Official high-quality SVG vector icon library designed for Bootstrap.',
            'homepage'    => 'https://icons.getbootstrap.com',
        ],
        [
            'name'        => 'fortawesome/fontawesome-free',
            'version'     => '6.7.2',
            'license'     => 'CC-BY-4.0 AND MIT',
            'type'        => 'frontend-icons',
            'category'    => 'frontend',
            'description' => 'Offline Font Awesome Free 6.7.2 icon compatibility stylesheet for imported shell themes.',
            'homepage'    => 'https://fontawesome.com',
        ],
        [
            'name'        => 'bigskysoftware/htmx',
            'version'     => '2.0.11',
            'license'     => 'BSD-2-Clause',
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'High-power tools for modern HTML: access AJAX, CSS Transitions, WebSockets and SSE.',
            'homepage'    => 'https://htmx.org',
        ],
        [
            'name'        => 'apache/echarts',
            'version'     => '6.1.0',
            'license'     => self::LICENSE_APACHE_2,
            'type'        => 'frontend-charts',
            'category'    => 'frontend',
            'description' => 'Enterprise-grade interactive charting, data visualization, and reporting engine.',
            'homepage'    => 'https://echarts.apache.org',
        ],
        [
            'name'        => 'gridstack/gridstack.js',
            'version'     => '14.1.1',
            'license'     => 'MIT',
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'Modern HTML5 dashboard layout manager and multi-column grid orchestrator.',
            'homepage'    => 'https://gridstackjs.com',
        ],
        [
            'name'        => 'leaflet/leaflet',
            'version'     => '1.9.4',
            'license'     => 'BSD-2-Clause',
            'type'        => 'frontend-maps',
            'category'    => 'frontend',
            'description' => 'Leading open-source JavaScript library for interactive maps and GPS tracking.',
            'homepage'    => 'https://leafletjs.com',
        ],
        [
            'name'        => 'sortablejs/sortable',
            'version'     => '1.15.7',
            'license'     => 'MIT',
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'Reorderable drag-and-drop lists and grid sorting for modern browsers and touch devices.',
            'homepage'    => 'https://sortablejs.github.io/Sortable/',
        ],
        [
            'name'        => 'orchidjs/tom-select',
            'version'     => '2.7.0',
            'license'     => self::LICENSE_APACHE_2,
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'Hybrid select box and autocomplete tag control with native Bootstrap 5 theming.',
            'homepage'    => 'https://tom-select.js.org',
        ],
        [
            'name'        => 'lukas-pierce/treeselectjs',
            'version'     => '1.0.2',
            'license'     => 'MIT',
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'Accessible hierarchical tree multi-select dropdown for permission groups and categories.',
            'homepage'    => 'https://github.com/lukas-pierce/treeselectjs',
        ],
        [
            'name'        => 'vkurko/calendar',
            'version'     => '5.24.0',
            'license'     => 'MIT',
            'type'        => 'frontend-calendar',
            'category'    => 'frontend',
            'description' => 'Responsive and accessible interactive calendar component for events and schedules.',
            'homepage'    => 'https://github.com/vkurko/calendar',
        ],
        [
            'name'        => 'swagger-api/swagger-ui',
            'version'     => '5.36.0',
            'license'     => self::LICENSE_APACHE_2,
            'type'        => 'frontend-docs',
            'category'    => 'frontend',
            'description' => 'Interactive OpenAPI 3.1 visual documentation and testing suite.',
            'homepage'    => 'https://swagger.io/tools/swagger-ui/',
        ],
        [
            'name'        => 'google/roboto-font',
            'version'     => '3.0',
            'license'     => self::LICENSE_APACHE_2,
            'type'        => 'frontend-font',
            'category'    => 'frontend',
            'description' => 'Geometric neo-grotesque sans-serif typeface family locally served for Ammonly UI.',
            'homepage'    => 'https://fonts.google.com/specimen/Roboto',
        ],
        [
            'name'        => 'kirilknysh/canvas-confetti',
            'version'     => '1.9.4',
            'license'     => 'ISC',
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'Performant 60fps canvas confetti particle micro-interactions for milestone celebrations.',
            'homepage'    => 'https://github.com/catdad/canvas-confetti',
        ],
        [
            'name'        => 'kamranahmedse/driver.js',
            'version'     => '1.14.0',
            'license'     => 'MIT',
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'Lightweight, powerful, and accessible guided onboarding tours and product walkthroughs.',
            'homepage'    => 'https://driverjs.com',
        ],
        [
            'name'        => 'floating-ui/floating-ui',
            'version'     => '1.8.0',
            'license'     => 'MIT',
            'type'        => 'frontend-library',
            'category'    => 'frontend',
            'description' => 'Modern DOM anchor and floating element positioning engine for tooltips and popovers.',
            'homepage'    => 'https://floating-ui.com',
        ],
    ];

    /**
     * Loads structured metadata for all frontend libraries and visual assets.
     *
     * @return array<int, array<string, string>> List of frontend library metadata definitions.
     */
    public static function load(): array
    {
        return self::FRONTEND_LIBRARIES;
    }
}
