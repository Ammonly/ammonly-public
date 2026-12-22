<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\DuplicateMatcherInterface;
use App\Core\Engine\Domain\Contract\FieldUiWidgetDefinitionInterface;
use App\Core\Engine\Domain\Contract\PatternFunctionInterface;
use DomainException;
use InvalidArgumentException;

/**
 * Central 3-Axis registry for field `<:fn:>` smart regex tokens (Axis 1),
 * visual UI/UX entry widgets (Axis 2), and single-field duplicate matchers (Axis 3).
 *
 * Enforces strict `UIType` compatibility and supports zero-core-edit extensions via `ModuleDiKeyAggregator`.
 *
 * @package App\Core\Engine\Application\Registry
 */
final class FieldMechanismRegistry
{
    private const string KEY_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/';

    /** @var array<string, PatternFunctionInterface> */
    private array $patternFunctions = [];

    /** @var array<string, FieldUiWidgetDefinitionInterface> */
    private array $uiWidgets = [];

    /** @var array<string, DuplicateMatcherInterface> */
    private array $duplicateMatchers = [];

    /**
     * @param iterable<PatternFunctionInterface>          $patternFunctions
     * @param iterable<FieldUiWidgetDefinitionInterface>  $uiWidgets
     * @param iterable<DuplicateMatcherInterface>         $duplicateMatchers
     */
    public function __construct(
        iterable $patternFunctions = [],
        iterable $uiWidgets = [],
        iterable $duplicateMatchers = [],
    ) {
        foreach ($patternFunctions as $fn) {
            $this->registerPatternFunction($fn, false);
        }
        foreach ($uiWidgets as $widget) {
            $this->registerUiWidget($widget, false);
        }
        foreach ($duplicateMatchers as $matcher) {
            $this->registerDuplicateMatcher($matcher, false);
        }
    }

    public function registerPatternFunction(PatternFunctionInterface $fn, bool $isCustom = false): void
    {
        $name = self::assertValidKey($fn->name(), 'pattern function');
        if ($isCustom && isset($this->patternFunctions[$name])) {
            throw new DomainException("Custom pattern function '{$name}' cannot override built-in '{$name}'.");
        }
        $this->patternFunctions[$name] = $fn;
    }

    public function registerUiWidget(FieldUiWidgetDefinitionInterface $widget, bool $isCustom = false): void
    {
        $name = self::assertValidKey($widget->name(), 'UI widget');
        if ($isCustom && isset($this->uiWidgets[$name])) {
            throw new DomainException("Custom UI widget '{$name}' cannot override built-in '{$name}'.");
        }
        $this->uiWidgets[$name] = $widget;
    }

    public function registerDuplicateMatcher(DuplicateMatcherInterface $matcher, bool $isCustom = false): void
    {
        $name = self::assertValidKey($matcher->name(), 'duplicate matcher');
        if ($isCustom && isset($this->duplicateMatchers[$name])) {
            throw new DomainException("Custom duplicate matcher '{$name}' cannot override built-in '{$name}'.");
        }
        $this->duplicateMatchers[$name] = $matcher;
    }

    public function getPatternFunction(string $name): ?PatternFunctionInterface
    {
        return $this->patternFunctions[$name] ?? null;
    }

    public function getUiWidget(string $name): ?FieldUiWidgetDefinitionInterface
    {
        return $this->uiWidgets[$name] ?? null;
    }

    public function getDuplicateMatcher(string $name): ?DuplicateMatcherInterface
    {
        return $this->duplicateMatchers[$name] ?? null;
    }

    /** @return array<string, PatternFunctionInterface> */
    public function allPatternFunctions(): array
    {
        return $this->patternFunctions;
    }

    /** @return array<string, FieldUiWidgetDefinitionInterface> */
    public function allUiWidgets(): array
    {
        return $this->uiWidgets;
    }

    /** @return array<string, DuplicateMatcherInterface> */
    public function allDuplicateMatchers(): array
    {
        return $this->duplicateMatchers;
    }

    public function isPatternFunctionCompatible(string $fnName, string $uitypeName): bool
    {
        $fn = $this->getPatternFunction($fnName);
        if ($fn === null) {
            return false;
        }

        return self::matchesUiType($fn->compatibleUiTypes(), $uitypeName);
    }

    public function isUiWidgetCompatible(string $widgetName, string $uitypeName): bool
    {
        if ($widgetName === '' || $widgetName === 'default') {
            return true;
        }
        $widget = $this->getUiWidget($widgetName);

        return $widget !== null && self::matchesUiType($widget->compatibleUiTypes(), $uitypeName);
    }

    public function isDuplicateMatcherCompatible(string $matcherName, string $uitypeName): bool
    {
        if ($matcherName === '') {
            return true;
        }
        $matcher = $this->getDuplicateMatcher($matcherName);

        return $matcher !== null && self::matchesUiType($matcher->compatibleUiTypes(), $uitypeName);
    }

    /**
     * Exports serializable 3-axis compatibility metadata for Module `#10 system_fields` UI filtering.
     *
     * @return array{
     *     pattern_functions: array<string, array{label: string, uitypes: list<string>, mask: array<string, mixed>}>,
     *     ui_widgets: array<string, array{label: string, uitypes: list<string>}>,
     *     duplicate_matchers: array<string, array{label: string, uitypes: list<string>}>
     * }
     */
    public function exportCatalogForFrontend(): array
    {
        $fns = [];
        foreach ($this->patternFunctions as $k => $fn) {
            $fns[$k] = [
                'label'   => $fn->label(),
                'uitypes' => $fn->compatibleUiTypes(),
                'mask'    => $fn->inputMaskSpec(),
            ];
        }
        $widgets = [];
        foreach ($this->uiWidgets as $k => $w) {
            $widgets[$k] = ['label' => $w->label(), 'uitypes' => $w->compatibleUiTypes()];
        }
        $matchers = [];
        foreach ($this->duplicateMatchers as $k => $m) {
            $matchers[$k] = ['label' => $m->label(), 'uitypes' => $m->compatibleUiTypes()];
        }

        return [
            'pattern_functions'  => $fns,
            'ui_widgets'         => $widgets,
            'duplicate_matchers' => $matchers,
        ];
    }

    /** @param list<string> $allowed */
    private static function matchesUiType(array $allowed, string $uitypeName): bool
    {
        return in_array('*', $allowed, true) || in_array($uitypeName, $allowed, true);
    }

    private static function assertValidKey(string $key, string $kind): string
    {
        $trimmed = trim($key);
        if (preg_match(self::KEY_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException(
                "Invalid {$kind} name '{$key}': expected lowercase snake_case (2-64 chars)."
            );
        }

        return $trimmed;
    }
}
