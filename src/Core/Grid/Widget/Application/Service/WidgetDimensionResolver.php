<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Resolves dimension field properties, status labels, date intervals, and drill-down URLs for widgets.
 */
final readonly class WidgetDimensionResolver
{
    public const string LABEL_EMPTY = '(None)';

    /**
     * Resolves physical column name for a given field key.
     *
     * @param array<int, FieldMetadata> $fields
     * @param string                    $fieldKey
     * @return string|null
     */
    public function resolveColumnName(array $fields, string $fieldKey): ?string
    {
        $field = $this->findFieldByKey($fields, $fieldKey);
        if ($field === null) {
            return null;
        }

        return $field->columnExpression !== '' ? $field->columnExpression : $field->fieldKey;
    }

    /**
     * Finds field metadata by logical key.
     *
     * @param array<int, FieldMetadata> $fields
     * @param string                    $fieldKey
     * @return FieldMetadata|null
     */
    public function findFieldByKey(array $fields, string $fieldKey): ?FieldMetadata
    {
        return array_find(
            $fields,
            static fn(FieldMetadata $field): bool =>
                $field->fieldKey === $fieldKey || $field->columnExpression === $fieldKey
        );
    }

    /**
     * Determines whether field represents a date/time data type.
     *
     * @param FieldMetadata $field
     * @return bool
     */
    public function isDateField(FieldMetadata $field): bool
    {
        $uitype = strtolower($field->uitypeName);
        if (in_array($uitype, ['date', 'datetime', 'time', 'created_at', 'updated_at'], true)) {
            return true;
        }

        return in_array(
            strtolower($field->fieldKey),
            ['created_at', 'updated_at', 'ended_at', 'due_date', 'date', 'last_login_at', 'locked_until'],
            true
        );
    }

    /**
     * Builds database-agnostic SQL expression for grouping dates by intervals.
     *
     * @param string $driver
     * @param string $tableAlias
     * @param string $col
     * @param string $interval (hour, day_of_week, day, week, month, quarter, year)
     * @return string
     */
    public function buildDateGroupExpression(string $driver, string $tableAlias, string $col, string $interval): string
    {
        $colExpr = "`{$tableAlias}`.`{$col}`";

        if ($driver === 'sqlite') {
            return match ($interval) {
                'hour'        => "strftime('%H:00', {$colExpr})",
                'day_of_week' => "CAST(((CAST(strftime('%w', {$colExpr}) AS INTEGER) + 6) % 7) + 1 AS TEXT)",
                'day'         => "strftime('%Y-%m-%d', {$colExpr})",
                'week'        => "strftime('%Y-W%W', {$colExpr})",
                'quarter'     => "strftime('%Y', {$colExpr}) || '-Q' || "
                    . "((CAST(strftime('%m', {$colExpr}) AS INTEGER) + 2) / 3)",
                'year'        => "strftime('%Y', {$colExpr})",
                default       => "strftime('%Y-%m', {$colExpr})",
            };
        }

        return match ($interval) {
            'hour'        => "DATE_FORMAT({$colExpr}, '%H:00')",
            'day_of_week' => "CAST(WEEKDAY({$colExpr}) + 1 AS CHAR)",
            'day'         => "DATE_FORMAT({$colExpr}, '%Y-%m-%d')",
            'week'        => "DATE_FORMAT({$colExpr}, '%Y-W%u')",
            'quarter'     => "CONCAT(YEAR({$colExpr}), '-Q', QUARTER({$colExpr}))",
            'year'        => "DATE_FORMAT({$colExpr}, '%Y')",
            default       => "DATE_FORMAT({$colExpr}, '%Y-%m')",
        };
    }

    /**
     * Resolves display label for ISO 1..7 day-of-week interval keys.
     */
    public function resolveDateIntervalLabel(string $interval, string $rawVal): string
    {
        if ($interval !== 'day_of_week') {
            return $rawVal;
        }

        return match ($rawVal) {
            '1'     => 'Monday',
            '2'     => 'Tuesday',
            '3'     => 'Wednesday',
            '4'     => 'Thursday',
            '5'     => 'Friday',
            '6'     => 'Saturday',
            '7'     => 'Sunday',
            default => $rawVal,
        };
    }

    /**
     * Resolves human-readable label from FieldMetadata and raw database value.
     *
     * @param FieldMetadata|null $field
     * @param string             $rawVal
     * @return string
     */
    public function resolveDisplayLabel(?FieldMetadata $field, string $rawVal): string
    {
        if ($rawVal === self::LABEL_EMPTY || $field === null) {
            return $rawVal;
        }

        if ($field->fieldKey === 'status_code') {
            return $this->resolveStatusCodeLabel($rawVal);
        }

        return $this->resolveStandardDisplayLabel($field, $rawVal);
    }

    /**
     * Resolves standard display label from field metadata.
     *
     * @param FieldMetadata $field
     * @param string        $rawVal
     * @return string
     */
    public function resolveStandardDisplayLabel(FieldMetadata $field, string $rawVal): string
    {
        $uitype = strtolower($field->uitypeName);
        $boolLabel = $this->resolveBooleanStatusLabel($field->fieldKey, $uitype, $rawVal);
        if ($boolLabel !== null) {
            return $boolLabel;
        }

        if (isset($field->filterOptions[$rawVal])) {
            return (string) $field->filterOptions[$rawVal];
        }

        return $rawVal;
    }

    /**
     * Resolves boolean status label if applicable.
     *
     * @param string $fieldKey
     * @param string $uitype
     * @param string $rawVal
     * @return string|null
     */
    public function resolveBooleanStatusLabel(string $fieldKey, string $uitype, string $rawVal): ?string
    {
        if ($fieldKey === 'status' && in_array($uitype, ['boolean', 'checkbox', 'integer', 'tinyint'], true)) {
            return match ($rawVal) {
                '1', 'true', 't'  => 'Success (OK)',
                '0', 'false', 'f' => 'Error / Failure',
                default           => $rawVal,
            };
        }

        if (in_array($uitype, ['boolean', 'checkbox'], true)) {
            return match ($rawVal) {
                '1', 'true', 't'  => 'Yes',
                '0', 'false', 'f' => 'No',
                default           => $rawVal,
            };
        }

        return null;
    }

    /**
     * Resolves status code label.
     *
     * @param string $rawVal
     * @return string
     */
    public function resolveStatusCodeLabel(string $rawVal): string
    {
        return match ($rawVal) {
            '200'   => '200 OK',
            '201'   => '201 Created',
            '204'   => '204 No Content',
            '400'   => '400 Bad Request',
            '401'   => '401 Unauthorized',
            '403'   => '403 Forbidden',
            '404'   => '404 Not Found',
            '422'   => '422 Unprocessable',
            '429'   => '429 Rate Limit',
            '500'   => '500 Server Error',
            '502'   => '502 Bad Gateway',
            '503'   => '503 Unavailable',
            '504'   => '504 Gateway Timeout',
            default => $rawVal,
        };
    }

    /**
     * Builds drill-down URL pointing to module DataGrid with active filter and column filters.
     *
     * @param string                $moduleName
     * @param int|null              $filterId
     * @param array<string, string> $columnFilters
     * @return string
     */
    public function buildDrilldownUrl(
        string $moduleName,
        ?int $filterId,
        array $columnFilters,
        ?string $routeUrl = null,
    ): string {
        $path = ($routeUrl !== null && trim($routeUrl) !== '')
            ? '/' . ltrim(trim($routeUrl), '/')
            : '/' . ltrim($moduleName, '/');
        $params = [];

        if ($filterId !== null && $filterId > 0) {
            $params['filter_id'] = (string) $filterId;
        }

        foreach ($columnFilters as $col => $val) {
            if ($val !== '' && $val !== self::LABEL_EMPTY) {
                $params["filter[{$col}]"] = $val;
            }
        }

        if (empty($params)) {
            return $path;
        }

        return $path . '?' . http_build_query($params);
    }
}
