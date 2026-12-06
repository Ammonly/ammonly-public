<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Format\Application\Service\UserNumberFormatService;

/**
 * Normalizer for numeric and currency column filters in DataGrids.
 *
 * Converts human input (e.g. '> 100', '10..50', '12,50', '1 250.00') into
 * safe, parameterized SQL conditions and bindings.
 *
 * @package App\Core\Grid
 */
final class NumericFilterNormalizer
{
    /** @var array<string, string> Supported comparison operators mapped to SQL equivalents. */
    private const array OPERATOR_MAP = [
        '>=' => '>=',
        '<=' => '<=',
        '!=' => '!=',
        '<>' => '!=',
        '>'  => '>',
        '<'  => '<',
        '='  => '=',
    ];

    /**
     * Normalizes a raw filter string for a numeric column into SQL condition and parameters.
     *
     * @param string $columnExpr SQL expression for the column (e.g. `t`.`price` or CAST(...) expression).
     * @param string $filterValue Raw search string entered by user.
     * @param string $paramPlaceholder Base parameter placeholder (e.g. ':filter_amount').
     * @return array{sql: string, params: array<string, mixed>}|null Condition array or null if non-numeric.
     */
    public static function normalize(string $columnExpr, string $filterValue, string $paramPlaceholder): ?array
    {
        $trimmed = trim($filterValue);
        if ($trimmed === '') {
            return null;
        }

        $result = self::tryParseOperator($columnExpr, $trimmed, $paramPlaceholder)
            ?? self::tryParseRange($columnExpr, $trimmed, $paramPlaceholder);

        return $result ?? self::tryParseSingleValue($columnExpr, $trimmed, $paramPlaceholder);
    }

    /**
     * Attempts to parse comparison operators (>, >=, <, <=, =, !=).
     *
     * @param string $columnExpr SQL column expression.
     * @param string $input User input string.
     * @param string $paramPlaceholder Parameter prefix.
     * @return array{sql: string, params: array<string, mixed>}|null
     */
    private static function tryParseOperator(string $columnExpr, string $input, string $paramPlaceholder): ?array
    {
        foreach (self::OPERATOR_MAP as $prefix => $sqlOp) {
            if (str_starts_with($input, $prefix)) {
                $rawVal = trim(substr($input, strlen($prefix)));
                $num = UserNumberFormatService::parseToFloat($rawVal, -999999999.0);
                if ($num !== -999999999.0 || $rawVal === '0') {
                    $pKey = "{$paramPlaceholder}_op";
                    return [
                        'sql'    => "{$columnExpr} {$sqlOp} {$pKey}",
                        'params' => [$pKey => $num],
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Resolves range separator string from input.
     */
    private static function resolveRangeSeparator(string $input): ?string
    {
        if (str_contains($input, '..')) {
            return '..';
        }

        return str_contains($input, ' - ') ? ' - ' : null;
    }

    /**
     * Attempts to parse range expressions (e.g. '10..50' or '10 - 50').
     *
     * @param string $columnExpr SQL column expression.
     * @param string $input User input string.
     * @param string $paramPlaceholder Parameter prefix.
     * @return array{sql: string, params: array<string, mixed>}|null
     */
    private static function tryParseRange(string $columnExpr, string $input, string $paramPlaceholder): ?array
    {
        $separator = self::resolveRangeSeparator($input);
        if ($separator === null) {
            return null;
        }

        $parts = explode($separator, $input, 2);
        if (count($parts) !== 2) {
            return null;
        }

        return self::buildRangeClause($columnExpr, trim($parts[0]), trim($parts[1]), $paramPlaceholder);
    }

    /**
     * Builds bounded BETWEEN SQL clause from parsed range parts.
     */
    private static function buildRangeClause(
        string $columnExpr,
        string $partMin,
        string $partMax,
        string $paramPlaceholder
    ): ?array {
        $min = UserNumberFormatService::parseToFloat($partMin, -999999999.0);
        $max = UserNumberFormatService::parseToFloat($partMax, -999999999.0);

        if (($min === -999999999.0 && $partMin !== '0') || ($max === -999999999.0 && $partMax !== '0')) {
            return null;
        }

        $pMin = "{$paramPlaceholder}_min";
        $pMax = "{$paramPlaceholder}_max";

        return [
            'sql'    => "{$columnExpr} BETWEEN {$pMin} AND {$pMax}",
            'params' => [$pMin => min($min, $max), $pMax => max($min, $max)],
        ];
    }

    /**
     * Attempts to parse a single numeric value (with commas, dots, spaces).
     *
     * @param string $columnExpr SQL column expression.
     * @param string $input User input string.
     * @param string $paramPlaceholder Parameter prefix.
     * @return array{sql: string, params: array<string, mixed>}|null
     */
    private static function tryParseSingleValue(string $columnExpr, string $input, string $paramPlaceholder): ?array
    {
        $formatService = new UserNumberFormatService();
        $canonical = $formatService->parseToCanonical($input);
        if ($canonical === null) {
            return null;
        }

        $pVal = "{$paramPlaceholder}_val";
        $pLike = "{$paramPlaceholder}_like";

        return [
            'sql'    => "({$columnExpr} = {$pVal} OR CAST({$columnExpr} AS CHAR) LIKE {$pLike})",
            'params' => [
                $pVal  => (float)$canonical,
                $pLike => SqlParameterSanitizer::likeContains($canonical),
            ],
        ];
    }
}
