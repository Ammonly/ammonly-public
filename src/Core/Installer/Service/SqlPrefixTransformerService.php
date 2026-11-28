<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Transforms database table, index, and constraint prefixes across SQL scripts.
 *
 * Ensures canonical DDL and DML scripts can be dynamically bound to any architectural
 * tier prefix ('p_' for Panel, 'h_' for Helpdesk, 'c_' for CRM, 's_' for Shop)
 * without hardcoding or schema mutation.
 *
 * @package App\Core\Installer\Service
 */
final class SqlPrefixTransformerService
{
    /** @var string Pattern matching table, index, or constraint identifiers with tier prefixes. */
    private const string TABLE_PREFIX_PATTERN =
        '/(?<!\w)(idx_|uk_|fk_)?([phstuca]_)(core|mod|rel|sys|logs|demo)_(\w+)/';


    /**
     * Transforms SQL text by substituting table and index prefixes with target prefix.
     *
     * @param string $sql Raw SQL string to transform.
     * @param string $targetPrefix Target prefix with or without trailing underscore (e.g. 'p_', 'h_', 'c_').
     * @return string Transformed SQL script.
     */
    public function transform(string $sql, string $targetPrefix): string
    {
        $normalizedPrefix = $this->normalizePrefix($targetPrefix);
        if ($normalizedPrefix === '') {
            return $sql;
        }

        $replaced = preg_replace_callback(
            self::TABLE_PREFIX_PATTERN,
            static function (array $matches) use ($normalizedPrefix): string {
                $qualifier = $matches[1];
                $type = $matches[3];
                $name = $matches[4];

                return $qualifier . $normalizedPrefix . $type . '_' . $name;
            },
            $sql
        );

        $transformed = $replaced ?? $sql;

        $cleanViews = preg_replace(
            '/CREATE\s+OR\s+REPLACE\s+VIEW\s+`?([a-zA-Z0-9_]+)`?\s+AS\s+SELECT\s+.*?\s+FROM\s+`?\1`?'
            . '(?:\s+WHERE\s+[^;]*)?;/is',
            '',
            $transformed
        );

        return $cleanViews ?? $transformed;
    }

    /**
     * Normalizes provided prefix to ensure single trailing underscore.
     *
     * @param string $prefix Raw prefix string.
     * @return string Normalized prefix.
     */
    public function normalizePrefix(string $prefix): string
    {
        $trimmed = trim($prefix);
        if ($trimmed === '') {
            return '';
        }

        return rtrim($trimmed, '_') . '_';
    }
}
