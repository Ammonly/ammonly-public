<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;

/**
 * Evaluates Joomla 6 `$this->countModules($condition)` position expressions (`sidebar-left`,
 * `'sidebar-left or sidebar-right'`, `'sidebar-left and sidebar-right'`, `'footer-1 + footer-2'`)
 * strictly without `eval()` using bounded token splitting.
 *
 * @package App\Core\Layout\Application\Service
 */
final readonly class PositionExpressionEvaluator
{
    /**
     * @param Closure(string): int $singlePositionCounter
     */
    public static function evaluate(string $expression, Closure $singlePositionCounter): int
    {
        $trimmed = trim($expression);
        if ($trimmed === '') {
            return 0;
        }
        if (preg_match('/^[\w-]+$/', $trimmed) === 1) {
            return $singlePositionCounter($trimmed);
        }

        $orParts = preg_split('/\s+(?:or|\|\|)\s+/i', $trimmed) ?: [$trimmed];
        $total = 0;
        foreach ($orParts as $part) {
            $total += self::evaluateAndBranch($part, $singlePositionCounter);
        }

        return $total;
    }

    /**
     * @param Closure(string): int $singlePositionCounter
     */
    private static function evaluateAndBranch(string $branch, Closure $singlePositionCounter): int
    {
        $andParts = preg_split('/\s+(?:and|&&)\s+/i', trim($branch)) ?: [$branch];
        if (count($andParts) > 1) {
            $sum = 0;
            foreach ($andParts as $part) {
                $val = self::evaluateSumBranch($part, $singlePositionCounter);
                if ($val <= 0) {
                    return 0;
                }
                $sum += $val;
            }
            return $sum;
        }

        return self::evaluateSumBranch($branch, $singlePositionCounter);
    }

    /**
     * @param Closure(string): int $singlePositionCounter
     */
    private static function evaluateSumBranch(string $branch, Closure $singlePositionCounter): int
    {
        $sumParts = explode('+', $branch);
        $sum = 0;
        foreach ($sumParts as $rawPos) {
            $pos = trim($rawPos, " \t\n\r\0\x0B()");
            if ($pos !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $pos) === 1) {
                $sum += $singlePositionCounter($pos);
            }
        }

        return $sum;
    }
}
