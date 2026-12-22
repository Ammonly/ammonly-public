<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract evaluating an Axis-1 `input_pattern` (`Regex + <:fn:>`) into a validation
 * status and canonical storage string without coupling `Domain` services to `Application` classes.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface FieldPatternEvaluatorInterface
{
    /**
     * Evaluates raw scalar input against `rawPattern` and returns a normalized tuple.
     *
     * @param array<string, mixed> $context
     * @return array{valid: bool, value: string, error: ?string}
     */
    public function evaluateToTuple(
        string $rawPattern,
        string $rawInput,
        array $context = [],
        string $fieldLabel = 'Value',
    ): array;
}
