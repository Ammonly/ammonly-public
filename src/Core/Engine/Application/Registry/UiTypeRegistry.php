<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\UiTypeTransformerInterface;
use App\Core\Engine\Domain\Contract\UiTypeDefinitionInterface;
use App\Core\Engine\Domain\Contract\UiTypeImportValidatorLookupInterface;
use App\Core\Engine\Domain\Contract\UiTypeImportValueValidatorInterface;
use DomainException;
use InvalidArgumentException;

/**
 * Central single-source-of-truth registry for all built-in and module-provided UiTypes.
 *
 * Keyed strictly by unique machine `name` (never by numeric IDs or reserved ID floors).
 *
 * @package App\Core\Engine\Application\Registry
 */
final class UiTypeRegistry implements UiTypeImportValidatorLookupInterface
{
    private const string NAME_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/';

    /** @var array<string, UiTypeDefinitionInterface> */
    private array $definitions = [];

    /**
     * @param iterable<int|string, UiTypeDefinitionInterface> $definitions Initial definitions.
     * @param bool                                            $strictCustomValidation Require validator for custom defs.
     */
    public function __construct(
        iterable $definitions = [],
        private readonly bool $strictCustomValidation = true,
    ) {
        foreach ($definitions as $definition) {
            $this->register($definition, false);
        }
    }

    /**
     * Registers a UiType definition keyed by its validated machine name.
     *
     * @throws DomainException          When a custom UiType collides with an already registered UiType name.
     * @throws InvalidArgumentException When the name, template path, or custom validator contract is invalid.
     */
    public function register(UiTypeDefinitionInterface $definition, bool $isCustom = false): void
    {
        $name = self::assertValidName($definition->name());

        if ($isCustom && isset($this->definitions[$name])) {
            throw new DomainException(
                "Custom UiType '{$name}' cannot override already registered UiType '{$name}'."
            );
        }

        if ($isCustom && $this->strictCustomValidation && $definition->validator() === null) {
            throw new InvalidArgumentException(
                "Custom UiType '{$name}' must provide a server-side validator."
            );
        }

        if ($definition->formTemplate() !== null) {
            UiTypeTemplateResolver::assertSafeTemplatePath($definition->formTemplate(), 'form');
        }
        if ($definition->searchTemplate() !== null) {
            UiTypeTemplateResolver::assertSafeTemplatePath($definition->searchTemplate(), 'search');
        }

        $this->definitions[$name] = $definition;
    }

    /**
     * Checks whether a UiType is registered by machine name.
     */
    public function has(string $name): bool
    {
        return isset($this->definitions[$name]);
    }

    /**
     * Returns the registered definition for a UiType machine name, or null if absent.
     */
    public function get(string $name): ?UiTypeDefinitionInterface
    {
        return $this->definitions[$name] ?? null;
    }

    /**
     * Returns all registered definitions indexed by machine name.
     *
     * @return array<string, UiTypeDefinitionInterface>
     */
    public function all(): array
    {
        return $this->definitions;
    }

    /**
     * Returns all registered UiType machine names.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->definitions);
    }

    /**
     * Resolves a validated form Twig template path for a UiType name.
     */
    public function resolveFormTemplate(string $name): ?string
    {
        $def = $this->get($name);

        return $def !== null ? UiTypeTemplateResolver::resolveSafeOrNull($def->formTemplate(), 'form') : null;
    }

    /**
     * Resolves a validated search Twig template path for a UiType name.
     */
    public function resolveSearchTemplate(string $name): ?string
    {
        $def = $this->get($name);

        return $def !== null ? UiTypeTemplateResolver::resolveSafeOrNull($def->searchTemplate(), 'search') : null;
    }

    /**
     * Returns the registered import validator for a UiType machine name, or null if absent.
     */
    public function getImportValidator(string $uitypeName): ?UiTypeImportValueValidatorInterface
    {
        return $this->get($uitypeName)?->importValidator();
    }

    /**
     * Returns all non-null transformers from registered definitions, deduplicated by object identity.
     *
     * @return list<UiTypeTransformerInterface>
     */
    public function transformers(): array
    {
        $result = [];
        $seen = [];
        foreach ($this->definitions as $definition) {
            $transformer = $definition->transformer();
            if (!$transformer instanceof UiTypeTransformerInterface) {
                continue;
            }
            $oid = spl_object_id($transformer);
            if (!isset($seen[$oid])) {
                $seen[$oid] = true;
                $result[] = $transformer;
            }
        }

        return $result;
    }

    /**
     * Validates a UiType machine name against the canonical lowercase snake_case pattern.
     *
     * @throws InvalidArgumentException When the name is empty or contains unsafe characters.
     */
    public static function assertValidName(string $name): string
    {
        $trimmed = trim($name);
        if (preg_match(self::NAME_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException(
                "Invalid UiType name '{$name}': expected lowercase snake_case (2-64 chars)."
            );
        }

        return $trimmed;
    }
}
