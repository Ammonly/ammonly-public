<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use Closure;
use PDO;
use PDOException;

/**
 * Synchronizes tag catalog entries across sibling tiers (`p_`, `h_`, `c_`, `s_`) strictly by
 * canonical `(module_name, group_name, value/label)` keys — never by raw auto-increment IDs.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class CrossTierTagMirrorSynchronizer
{
    private const array TIER_PREFIXES = ['p_', 'h_', 'c_', 's_'];
    private const string TAG_VALUE_SUFFIX = 'core_tag_value_records';
    private const string TAG_GROUP_SUFFIX = 'core_tag_records';
    private const string MODULE_TABLE_SUFFIX = 'core_module_records';

    /**
     * @param Closure(string): bool             $tableExists
     * @param Closure(string, int): string      $resolveLinkTable
     * @param Closure(string, int, string): void $purgeLinks
     */
    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
        private Closure $tableExists,
        private Closure $resolveLinkTable,
        private Closure $purgeLinks,
    ) {
    }

    /** @param array<string, mixed> $tag */
    public function mirrorTagValueAcrossTiers(array $tag): void
    {
        $sourceCtx = $this->resolveCanonicalSourceContext(
            (int) ($tag['module_id'] ?? 0),
            (int) ($tag['tag_group_id'] ?? 0)
        );
        if ($sourceCtx === null) {
            return;
        }

        foreach ($this->getSiblingPrefixes() as $prefix) {
            $this->mirrorTagIntoSingleTier($prefix, $sourceCtx['module_name'], $sourceCtx['group_name'], $tag);
        }
    }

    /** @param array{label: string, value: string, color: string, special_access: int} $fields */
    public function updateCanonicalTagAcrossSiblings(
        int $moduleId,
        int $groupId,
        string $matchValue,
        string $matchLabel,
        array $fields,
    ): void {
        $sourceCtx = $this->resolveCanonicalSourceContext($moduleId, $groupId);
        if ($sourceCtx === null) {
            return;
        }

        foreach ($this->getSiblingPrefixes() as $prefix) {
            $this->updateCanonicalTagInTier(
                $prefix,
                $sourceCtx['module_name'],
                $sourceCtx['group_name'],
                $matchValue,
                $matchLabel,
                $fields
            );
        }
    }

    public function deleteCanonicalTagAcrossSiblings(
        int $moduleId,
        int $groupId,
        string $matchValue,
        string $deletedLabel,
    ): void {
        $sourceCtx = $this->resolveCanonicalSourceContext($moduleId, $groupId);
        if ($sourceCtx === null) {
            return;
        }

        foreach ($this->getSiblingPrefixes() as $prefix) {
            $this->deleteCanonicalTagInTier(
                $prefix,
                $sourceCtx['module_name'],
                $sourceCtx['group_name'],
                $matchValue,
                $deletedLabel
            );
        }
    }

    /** @param array<string, mixed> $tag */
    private function mirrorTagIntoSingleTier(
        string $targetPrefix,
        string $moduleName,
        string $groupName,
        array $tag,
    ): void {
        $targetValName = $targetPrefix . self::TAG_VALUE_SUFFIX;
        if (!($this->tableExists)($targetValName)) {
            return;
        }
        $targetIds = $this->resolveTargetTierIds($targetPrefix, $moduleName, $groupName);
        if ($targetIds === null) {
            return;
        }

        $val = (string) ($tag['value'] ?? '');
        $lbl = (string) ($tag['label'] ?? '');
        $quotedTable = SqlIdentifierValidator::quote($targetValName);
        try {
            $check = $this->pdo->prepare(
                "SELECT `id` FROM {$quotedTable} WHERE `tag_group_id` = :gid AND `module_id` = :mid "
                . 'AND (LOWER(`value`) = LOWER(:val) OR LOWER(`label`) = LOWER(:lbl)) LIMIT 1'
            );
            $check->execute([
                ':gid' => $targetIds['group_id'],
                ':mid' => $targetIds['module_id'],
                ':val' => $val,
                ':lbl' => $lbl,
            ]);
            if ($check->fetchColumn() !== false) {
                return;
            }

            $ins = $this->pdo->prepare(
                "INSERT INTO {$quotedTable} (`tag_group_id`, `module_id`, `value`, `label`, "
                . '`color`, `sort_order`, `special_access`, `created_by`, `owner`) '
                . 'VALUES (:gid, :mid, :val, :lbl, :clr, :sort, :acc, :uid1, :uid2)'
            );
            $ins->execute([
                ':gid'  => $targetIds['group_id'],
                ':mid'  => $targetIds['module_id'],
                ':val'  => $val,
                ':lbl'  => $lbl,
                ':clr'  => (string) ($tag['color'] ?? 'blue'),
                ':sort' => (int) ($tag['sort_order'] ?? 10),
                ':acc'  => (int) ($tag['special_access'] ?? 1),
                ':uid1' => 1,
                ':uid2' => 1,
            ]);
        } catch (PDOException $e) {
            error_log('[CrossTierTagMirrorSynchronizer] mirrorTagValueAcrossTiers skipped: ' . $e->getMessage());
        }
    }

    /** @param array{label: string, value: string, color: string, special_access: int} $fields */
    private function updateCanonicalTagInTier(
        string $targetPrefix,
        string $moduleName,
        string $groupName,
        string $matchValue,
        string $matchLabel,
        array $fields,
    ): void {
        $targetValName = $targetPrefix . self::TAG_VALUE_SUFFIX;
        $targetIds = ($this->tableExists)($targetValName)
            ? $this->resolveTargetTierIds($targetPrefix, $moduleName, $groupName)
            : null;
        if ($targetIds === null) {
            return;
        }

        $quotedTable = SqlIdentifierValidator::quote($targetValName);
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET `label` = :lbl, `value` = :val, `color` = :clr, `special_access` = :acc "
                . 'WHERE `tag_group_id` = :gid AND `module_id` = :mid '
                . 'AND (LOWER(`value`) = LOWER(:match_val) OR LOWER(`label`) = LOWER(:match_lbl))'
            );
            $stmt->execute([
                ':lbl'       => $fields['label'],
                ':val'       => $fields['value'],
                ':clr'       => $fields['color'],
                ':acc'       => $fields['special_access'],
                ':gid'       => $targetIds['group_id'],
                ':mid'       => $targetIds['module_id'],
                ':match_val' => $matchValue,
                ':match_lbl' => $matchLabel,
            ]);
        } catch (PDOException $e) {
            error_log('[CrossTierTagMirrorSynchronizer] updateTagAcrossTiers skipped: ' . $e->getMessage());
        }
    }

    private function deleteCanonicalTagInTier(
        string $targetPrefix,
        string $moduleName,
        string $groupName,
        string $matchValue,
        string $matchLabel,
    ): void {
        $targetValName = $targetPrefix . self::TAG_VALUE_SUFFIX;
        $targetIds = ($this->tableExists)($targetValName)
            ? $this->resolveTargetTierIds($targetPrefix, $moduleName, $groupName)
            : null;
        if ($targetIds === null) {
            return;
        }

        $quotedTable = SqlIdentifierValidator::quote($targetValName);
        try {
            $find = $this->pdo->prepare(
                "SELECT `id` FROM {$quotedTable} WHERE `tag_group_id` = :gid AND `module_id` = :mid "
                . 'AND (LOWER(`value`) = LOWER(:match_val) OR LOWER(`label`) = LOWER(:match_lbl))'
            );
            $find->execute([
                ':gid'       => $targetIds['group_id'],
                ':mid'       => $targetIds['module_id'],
                ':match_val' => $matchValue,
                ':match_lbl' => $matchLabel,
            ]);
            $matchedIds = array_map('intval', $find->fetchAll(PDO::FETCH_COLUMN));
            if ($matchedIds === []) {
                return;
            }

            $targetLinkTable = ($this->resolveLinkTable)($targetPrefix, $targetIds['module_id']);
            $del = $this->pdo->prepare("DELETE FROM {$quotedTable} WHERE `id` = :id AND `tag_group_id` = :gid");
            foreach ($matchedIds as $localTagId) {
                if ($targetLinkTable !== '' && ($this->tableExists)($targetLinkTable)) {
                    ($this->purgeLinks)($targetLinkTable, $localTagId, $matchLabel);
                }
                $del->execute([':id' => $localTagId, ':gid' => $targetIds['group_id']]);
            }
        } catch (PDOException $e) {
            error_log('[CrossTierTagMirrorSynchronizer] deleteValue tier sync skipped: ' . $e->getMessage());
        }
    }

    /** @return array{module_name: string, group_name: string}|null */
    private function resolveCanonicalSourceContext(int $moduleId, int $groupId): ?array
    {
        if ($moduleId <= 0 || $groupId <= 0) {
            return null;
        }

        $modTable = SqlIdentifierValidator::quote($this->tablePrefix . self::MODULE_TABLE_SUFFIX);
        $grpTable = SqlIdentifierValidator::quote($this->tablePrefix . self::TAG_GROUP_SUFFIX);
        try {
            $modStmt = $this->pdo->prepare("SELECT `name` FROM {$modTable} WHERE `id` = :mid LIMIT 1");
            $modStmt->execute([':mid' => $moduleId]);
            $moduleName = trim((string) ($modStmt->fetchColumn() ?: ''));

            $grpStmt = $this->pdo->prepare("SELECT `name` FROM {$grpTable} WHERE `id` = :gid LIMIT 1");
            $grpStmt->execute([':gid' => $groupId]);
            $groupName = trim((string) ($grpStmt->fetchColumn() ?: ''));
        } catch (PDOException $e) {
            error_log('[CrossTierTagMirrorSynchronizer] resolveCanonicalSourceContext failed: ' . $e->getMessage());

            return null;
        }

        return ($moduleName !== '' && $groupName !== '')
            ? ['module_name' => $moduleName, 'group_name' => $groupName]
            : null;
    }

    /** @return array{module_id: int, group_id: int}|null */
    private function resolveTargetTierIds(string $targetPrefix, string $moduleName, string $groupName): ?array
    {
        $modName = $targetPrefix . self::MODULE_TABLE_SUFFIX;
        $grpName = $targetPrefix . self::TAG_GROUP_SUFFIX;
        if (!($this->tableExists)($modName) || !($this->tableExists)($grpName)) {
            return null;
        }

        return $this->queryTargetTierIds($modName, $grpName, $moduleName, $groupName);
    }

    /** @return array{module_id: int, group_id: int}|null */
    private function queryTargetTierIds(
        string $modName,
        string $grpName,
        string $moduleName,
        string $groupName,
    ): ?array {
        $modTable = SqlIdentifierValidator::quote($modName);
        $grpTable = SqlIdentifierValidator::quote($grpName);
        try {
            $modStmt = $this->pdo->prepare("SELECT `id` FROM {$modTable} WHERE `name` = :mname LIMIT 1");
            $modStmt->execute([':mname' => $moduleName]);
            $targetModId = (int) ($modStmt->fetchColumn() ?: 0);
            if ($targetModId <= 0) {
                return null;
            }
            $grpStmt = $this->pdo->prepare(
                "SELECT `id` FROM {$grpTable} WHERE `name` = :gname AND `module_id` = :mid LIMIT 1"
            );
            $grpStmt->execute([':gname' => $groupName, ':mid' => $targetModId]);
            $targetGrpId = (int) ($grpStmt->fetchColumn() ?: 0);

            return $targetGrpId > 0 ? ['module_id' => $targetModId, 'group_id' => $targetGrpId] : null;
        } catch (PDOException $e) {
            error_log('[CrossTierTagMirrorSynchronizer] resolveTargetTierIds failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @return list<string> */
    private function getSiblingPrefixes(): array
    {
        return array_values(array_filter(
            self::TIER_PREFIXES,
            fn(string $prefix): bool => $prefix !== $this->tablePrefix
        ));
    }
}
