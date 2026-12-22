<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable evaluation result of an Axis-1 extended regex / `<:fn:>` pattern.
 *
 * @package App\Core\Engine\Application\FieldMechanism
 */
final readonly class SmartPatternEvaluationResult
{
    /**
     * @param list<string> $matchedFunctions
     */
    public function __construct(
        public bool $isValid,
        public string $storageValue,
        public ?string $errorMessage = null,
        public array $matchedFunctions = [],
    ) {
    }
}
