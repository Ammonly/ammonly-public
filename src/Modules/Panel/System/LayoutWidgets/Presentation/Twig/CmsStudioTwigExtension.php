<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\LayoutWidgets\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\LayoutWidgets\Domain\Service\PluginArchetypeRegistry;
use Twig\Attribute\AsTwigFunction;
use Twig\Extension\AttributeExtension;

/**
 * Declarative Twig 3.31+ `AttributeExtension` exposing `plugin_archetype()`, `plugin_html_content()`,
 * `plugin_params_data()`, and `plugin_archetypes_catalog()` for 8/12 Visual Studio views.
 *
 * @package App\Modules\Panel\System\LayoutWidgets\Presentation\Twig
 */
final class CmsStudioTwigExtension extends AttributeExtension
{
    /**
     * @param mixed $record
     * @return array<string, mixed>
     */
    #[AsTwigFunction('plugin_archetype')]
    public static function resolvePluginArchetype(mixed $record): array
    {
        return PluginArchetypeRegistry::resolve(is_array($record) ? $record : []);
    }

    /** @param mixed $record */
    #[AsTwigFunction('plugin_html_content')]
    public static function extractPluginHtml(mixed $record): string
    {
        return PluginArchetypeRegistry::extractHtmlContent(is_array($record) ? $record : []);
    }

    /**
     * @param mixed $record
     * @return array<string, mixed>
     */
    #[AsTwigFunction('plugin_params_data')]
    public static function extractPluginParams(mixed $record): array
    {
        return PluginArchetypeRegistry::extractParamsArray(is_array($record) ? $record : []);
    }

    /** @return array<string, array{label: string, tone: string, icon: string}> */
    #[AsTwigFunction('plugin_archetypes_catalog')]
    public static function archetypesCatalog(): array
    {
        return PluginArchetypeRegistry::catalog();
    }
}
