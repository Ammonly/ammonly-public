<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\PatternFunctionInterface;
use Closure;

/**
 * Immutable closure-backed Axis-1 `<:fn:>` smart regex function definition.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class BuiltInPatternFunction implements PatternFunctionInterface
{
    /**
     * @param list<string>                                        $compatibleUiTypes
     * @param Closure(string, array<string, mixed>, ?string):bool $validator
     * @param Closure(string, array<string, mixed>, ?string):string $normalizer
     * @param array<string, mixed>                                $maskSpec
     */
    public function __construct(
        private string $name,
        private string $label,
        private array $compatibleUiTypes,
        private string $subPattern,
        private Closure $validator,
        private Closure $normalizer,
        private array $maskSpec = [],
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function label(): string
    {
        return $this->label;
    }

    /** @return list<string> */
    public function compatibleUiTypes(): array
    {
        return $this->compatibleUiTypes;
    }

    public function subPattern(): string
    {
        return $this->subPattern;
    }

    /** @param array<string, mixed> $context */
    public function validate(string $matchedValue, array $context = [], ?string $argumentField = null): bool
    {
        return ($this->validator)($matchedValue, $context, $argumentField);
    }

    /** @param array<string, mixed> $context */
    public function toStorage(string $matchedValue, array $context = [], ?string $argumentField = null): string
    {
        return ($this->normalizer)($matchedValue, $context, $argumentField);
    }

    /** @return array<string, mixed> */
    public function inputMaskSpec(): array
    {
        return $this->maskSpec;
    }
}
