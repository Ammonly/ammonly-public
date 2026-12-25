<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\SmartPatternEngine;
use App\Core\Engine\Application\Registry\FieldMechanismRegistryFactory;
use App\Core\Engine\Application\Registry\UiTypeRegistry;
use App\Core\Engine\Application\Service\DeclarativeFieldPayloadNormalizer;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Twig\Environment as TwigEnvironment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig helper extension resolving validated form and search templates from `UiTypeRegistry`.
 *
 * Supports late-binding via `setRegistry()` during two-phase HTTP bootstrap and verifies
 * template existence on the active Twig loader to prevent runtime 500 loader errors.
 *
 * @package App\Core\Engine\Presentation\Twig
 */
final class TwigUiTypeExtension extends AbstractExtension
{
    public function __construct(private ?UiTypeRegistry $registry = null)
    {
    }

    /**
     * Binds or updates the active `UiTypeRegistry` instance after DI/Engine bootstrap.
     */
    public function setRegistry(?UiTypeRegistry $registry): void
    {
        $this->registry = $registry;
    }

    /**
     * Returns the bound `UiTypeRegistry` instance, if any.
     */
    public function getRegistry(): ?UiTypeRegistry
    {
        return $this->registry;
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction(
                'uitype_form_template',
                $this->resolveFormTemplateInEnvironment(...),
                ['needs_environment' => true]
            ),
            new TwigFunction(
                'uitype_search_template',
                $this->resolveSearchTemplateInEnvironment(...),
                ['needs_environment' => true]
            ),
            new TwigFunction(
                'field_mechanism_spec',
                $this->resolveFieldMechanismSpec(...),
            ),
            new TwigFunction(
                'field_mechanism_catalog',
                $this->resolveFieldMechanismCatalog(...),
            ),
            new TwigFunction(
                'plugin_field_mechanism_spec',
                $this->resolvePluginFieldMechanismSpec(...),
            ),
        ];
    }

    /**
     * Builds the client-side 3-axis descriptor (`widget`, `dupMode`, `patternRule`, `bounds`) for a field.
     *
     * @return array<string, mixed>
     */
    public function resolveFieldMechanismSpec(FieldMetadata|null $field): array
    {
        if (!$field instanceof FieldMetadata) {
            return [];
        }
        $registry = FieldMechanismRegistryFactory::fromBasePath(dirname(__DIR__, 5));

        return (new SmartPatternEngine($registry))->buildClientDescriptor($field);
    }

    /**
     * Exports the 3-axis UIType compatibility catalog for Module `#10 system_fields` UI filtering.
     *
     * @return array<string, mixed>
     */
    public function resolveFieldMechanismCatalog(): array
    {
        return FieldMechanismRegistryFactory::fromBasePath(dirname(__DIR__, 5))->exportCatalogForFrontend();
    }

    /**
     * Builds the Axis-1/Axis-2 client mechanism descriptor for non-CRUD plugin fields (with `dupMode` stripped).
     *
     * @param array<string, mixed> $fieldSpec
     * @return array<string, mixed>
     */
    public function resolvePluginFieldMechanismSpec(array $fieldSpec, ?string $moduleName = null): array
    {
        $registry = FieldMechanismRegistryFactory::fromBasePath(dirname(__DIR__, 5));
        $prefix = (new TierPrefixResolver())->resolvePrefix();
        $normalizer = new DeclarativeFieldPayloadNormalizer(null, $prefix, $registry, null, true);

        return $normalizer->buildPublicPluginMechanismSpec($fieldSpec, $moduleName);
    }

    /**
     * Resolves a validated form Twig template path and verifies it exists in the Twig loader.
     */
    public function resolveFormTemplateInEnvironment(
        TwigEnvironment $env,
        FieldMetadata|string|null $fieldOrName,
    ): ?string {
        $path = $this->resolveFormTemplate($fieldOrName);

        return ($path !== null && $env->getLoader()->exists($path)) ? $path : null;
    }

    /**
     * Resolves a validated search Twig template path and verifies it exists in the Twig loader.
     */
    public function resolveSearchTemplateInEnvironment(
        TwigEnvironment $env,
        FieldMetadata|string|null $fieldOrName,
    ): ?string {
        $path = $this->resolveSearchTemplate($fieldOrName);

        return ($path !== null && $env->getLoader()->exists($path)) ? $path : null;
    }

    /**
     * Resolves a validated form Twig template path for a field metadata object or UiType name.
     */
    public function resolveFormTemplate(FieldMetadata|string|null $fieldOrName): ?string
    {
        if ($this->registry === null) {
            return null;
        }
        $name = self::extractName($fieldOrName);

        return $name !== null ? $this->registry->resolveFormTemplate($name) : null;
    }

    /**
     * Resolves a validated search Twig template path for a field metadata object or UiType name.
     */
    public function resolveSearchTemplate(FieldMetadata|string|null $fieldOrName): ?string
    {
        if ($this->registry === null) {
            return null;
        }
        $name = self::extractName($fieldOrName);

        return $name !== null ? $this->registry->resolveSearchTemplate($name) : null;
    }

    private static function extractName(FieldMetadata|string|null $fieldOrName): ?string
    {
        if ($fieldOrName instanceof FieldMetadata) {
            return $fieldOrName->uitypeName !== '' ? $fieldOrName->uitypeName : null;
        }
        if (is_string($fieldOrName) && trim($fieldOrName) !== '') {
            return trim($fieldOrName);
        }

        return null;
    }
}
