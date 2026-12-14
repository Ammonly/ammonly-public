<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;

/**
 * Generates parameterized SQL WHERE predicates for multi-value `view_access`,
 * `allowed_profile_ids`, and `allowed_access_ids` across MariaDB and SQLite.
 */
final readonly class VisibilitySqlFilterBuilder
{
    private StorefrontViewAccessPolicy $policy;

    public function __construct(?StorefrontViewAccessPolicy $policy = null)
    {
        $this->policy = $policy ?? new StorefrontViewAccessPolicy();
    }

    /**
     * Builds a parameterized SQL boolean expression and binds values into `$params`.
     *
     * Supports scalar `'guest'`, CSV `'guest,public'`, and JSON `'["guest","public"]'` stored in `view_access`,
     * plus optional `allowed_profile_ids` and `allowed_access_ids` JSON/CSV scoping columns.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $params  Modified by reference with bound `:vis_*` parameters.
     */
    public function buildWherePredicate(
        array $context,
        array &$params,
        string $tableAlias = '',
        bool $includeProfileAndAccessColumns = false,
        string $paramPrefix = 'vis',
    ): string {
        $cleanPrefix = preg_replace('/\W/', '', $paramPrefix) ?: 'vis';
        $colPrefix = $tableAlias !== '' ? (SqlIdentifierValidator::quote($tableAlias) . '.') : '';
        $accessClause = $this->buildViewAccessClause($context, $params, $colPrefix, $cleanPrefix);

        if (!$includeProfileAndAccessColumns) {
            return $accessClause;
        }

        $scopeClause = $this->buildProfileAndAccessClause($context, $params, $colPrefix, $cleanPrefix);

        return '(' . $accessClause . ' AND ' . $scopeClause . ')';
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $params
     */
    private function buildViewAccessClause(
        array $context,
        array &$params,
        string $colPrefix,
        string $paramPrefix,
    ): string {
        $levels = $this->policy->resolveAllowedQueryLevels($context);
        if ($levels === []) {
            return '1 = 0';
        }

        $col = $colPrefix . '`view_access`';
        $orParts = [];
        foreach ($levels as $idx => $level) {
            $eqKey = ':' . $paramPrefix . '_lvl_' . $idx;
            $csvKey = ':' . $paramPrefix . '_csv_' . $idx;
            $jsonKey = ':' . $paramPrefix . '_jsn_' . $idx;
            $params[$eqKey] = $level;
            $params[$csvKey] = '%,' . $level . ',%';
            $params[$jsonKey] = '%"' . $level . '"%';
            $orParts[] = "{$col} = {$eqKey}"
                . " OR CONCAT(',', REPLACE({$col}, ' ', ''), ',') LIKE {$csvKey}"
                . " OR {$col} LIKE {$jsonKey}";
        }

        return '(' . implode(' OR ', $orParts) . ')';
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $params
     */
    private function buildProfileAndAccessClause(
        array $context,
        array &$params,
        string $colPrefix,
        string $paramPrefix,
    ): string {
        if (($context['has_visibility_superuser'] ?? false) === true) {
            return '1 = 1';
        }

        $profCol = $colPrefix . '`allowed_profile_ids`';
        $accCol = $colPrefix . '`allowed_access_ids`';
        $unrestricted = "((({$profCol} IS NULL OR {$profCol} = '' OR {$profCol} = '[]')"
            . " AND ({$accCol} IS NULL OR {$accCol} = '' OR {$accCol} = '[]')))";

        $isAuth = ($context['is_authenticated'] ?? false) === true
            || (is_numeric($context['user_id'] ?? null) && (int) $context['user_id'] > 0);
        if (!$isAuth) {
            return $unrestricted;
        }

        $matchParts = [$unrestricted];
        $this->appendIdScopeLikes($matchParts, $params, $profCol, $context['profile_id'] ?? null, $paramPrefix . '_pf');
        $this->appendIdScopeLikes($matchParts, $params, $accCol, $context['access_id'] ?? null, $paramPrefix . '_ac');

        return '(' . implode(' OR ', $matchParts) . ')';
    }

    /**
     * @param list<string>         $matchParts
     * @param array<string, mixed> $params
     */
    private function appendIdScopeLikes(
        array &$matchParts,
        array &$params,
        string $col,
        mixed $rawActorId,
        string $keyBase,
    ): void {
        if (!is_numeric($rawActorId) || (int) $rawActorId <= 0) {
            return;
        }
        $id = (int) $rawActorId;
        $numLike = ':' . $keyBase . '_num';
        $strLike = ':' . $keyBase . '_str';
        $params[$numLike] = '%,' . $id . ',%';
        $params[$strLike] = '%"' . $id . '"%';
        $normalized = "CONCAT(',', REPLACE(REPLACE(REPLACE({$col}, '[', ''), ']', ''), ' ', ''), ',')";
        $matchParts[] = "({$normalized} LIKE {$numLike} OR {$col} LIKE {$strLike})";
    }
}
