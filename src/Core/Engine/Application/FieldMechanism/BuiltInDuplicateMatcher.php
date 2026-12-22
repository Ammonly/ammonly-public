<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\DuplicateMatcherInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use Closure;

/**
 * Immutable closure-backed Axis-3 single-field duplicate matcher definition.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class BuiltInDuplicateMatcher implements DuplicateMatcherInterface
{
    /**
     * @param list<string>                                                             $compatibleUiTypes
     * @param Closure(mixed, FieldMetadata, array<string, mixed>):list<string>         $tokenizer
     */
    public function __construct(
        private string $name,
        private string $label,
        private array $compatibleUiTypes,
        private Closure $tokenizer,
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

    /**
     * @param array<string, mixed> $context
     * @return list<string>
     */
    public function buildTokens(mixed $value, FieldMetadata $field, array $context = []): array
    {
        return ($this->tokenizer)($value, $field, $context);
    }
}
