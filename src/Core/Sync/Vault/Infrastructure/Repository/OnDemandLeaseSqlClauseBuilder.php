<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Reusable SQL predicate builder enforcing record-level `ephemeral_lease_records` membership (BOLA)
 * on hydrated (`is_ephemeral = 1`) business records across `On-Demand` tiers.
 */
final readonly class OnDemandLeaseSqlClauseBuilder
{
    /**
     * Builds an `AND (...)` SQL fragment guarding ephemeral rows by active caller/company lease membership.
     *
     * @param int|list<int>|null $companyId
     */
    public static function buildClause(
        PDO $pdo,
        AppTier $tier,
        string $moduleName,
        string $recordIdExpr,
        ?string $isEphemeralExpr = null,
        ?int $actorId = null,
        int|array|null $companyId = null,
    ): string {
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $recsTable = $tier->coreTable('ephemeral_lease_records');
        $aliases = TierResidencyPolicy::moduleLeaseAliases($moduleName);
        $active = $aliases !== []
            && (new TierResidencyPolicy($pdo))->isOnDemandTier($tier, $pdo)
            && SqlTableSchemaHelper::tableExists($pdo, $leasesTable)
            && SqlTableSchemaHelper::tableExists($pdo, $recsTable);
        if (!$active) {
            return '';
        }

        $modTable = TierResidencyPolicy::resolveModuleTableName($tier, $moduleName);
        $qualifiedRecordId = ($modTable !== null && !str_contains($recordIdExpr, '.'))
            ? SqlIdentifierValidator::quote($modTable) . '.' . SqlIdentifierValidator::quote(trim($recordIdExpr, '` '))
            : $recordIdExpr;
        $qualifiedEphem = ($isEphemeralExpr !== null && $modTable !== null && !str_contains($isEphemeralExpr, '.'))
            ? SqlIdentifierValidator::quote($modTable) . '.'
                . SqlIdentifierValidator::quote(trim($isEphemeralExpr, '` '))
            : $isEphemeralExpr;

        $qLeases = SqlIdentifierValidator::quote($leasesTable);
        $qRecs = SqlIdentifierValidator::quote($recsTable);
        $aliasLiterals = implode(', ', array_map(static fn(string $a): string => (string) $pdo->quote($a), $aliases));
        $now = (string) $pdo->quote(gmdate('Y-m-d H:i:s.u'));
        $principalSql = self::buildPrincipalPredicate($pdo, $tier, $actorId, $companyId);
        $existsSql = "EXISTS (SELECT 1 FROM {$qRecs} lr "
            . "INNER JOIN {$qLeases} l ON l.`lease_uuid` = lr.`lease_uuid` "
            . "WHERE lr.`module_name` IN ({$aliasLiterals}) AND lr.`record_id` = {$qualifiedRecordId} "
            . "AND {$principalSql} AND l.`status` = 'ready' AND l.`special_access` = 1 "
            . "AND l.`expires_at` > {$now} AND lr.`expires_at` > {$now})";

        $hasEphemCol = $qualifiedEphem !== null
            && $modTable !== null
            && SqlTableSchemaHelper::hasColumn($pdo, $modTable, 'is_ephemeral');

        return $hasEphemCol
            ? " AND (COALESCE({$qualifiedEphem}, 0) = 0 OR {$existsSql})"
            : " AND {$existsSql}";
    }

    /** @param int|list<int>|null $companyId */
    private static function buildPrincipalPredicate(
        PDO $pdo,
        AppTier $tier,
        ?int $actorId,
        int|array|null $companyId,
    ): string {
        $safeActor = ($actorId !== null && $actorId > 0) ? $actorId : null;
        $safeCompanies = array_values(array_unique(array_filter(
            array_map('intval', (array) ($companyId ?? [])),
            static fn(int $id): bool => $id > 0
        )));
        $usersTable = $tier->moduleTable('users');
        $userCols = $safeCompanies !== [] ? SqlTableSchemaHelper::getTableColumns($pdo, $usersTable) : [];
        $companyMemberSql = '';
        if ($safeCompanies !== [] && isset($userCols['company_id'], $userCols['b2b_membership_verified'])) {
            $qUsers = SqlIdentifierValidator::quote($usersTable);
            $saUser = isset($userCols['special_access']) ? ' AND u.`special_access` = 1' : '';
            $compPred = count($safeCompanies) === 1
                ? "u.`company_id` = {$safeCompanies[0]}"
                : ('u.`company_id` IN (' . implode(', ', $safeCompanies) . ')');
            $companyMemberSql = "EXISTS (SELECT 1 FROM {$qUsers} u WHERE u.`id` = l.`actor_id` "
                . "AND {$compPred} AND u.`b2b_membership_verified` = 1{$saUser})";
        }

        return match (true) {
            $safeActor !== null && $companyMemberSql !== '' => "(l.`actor_id` = {$safeActor} OR {$companyMemberSql})",
            $safeActor !== null                             => "l.`actor_id` = {$safeActor}",
            $companyMemberSql !== ''                        => $companyMemberSql,
            default                                         => 'l.`actor_id` IS NOT NULL',
        };
    }
}
