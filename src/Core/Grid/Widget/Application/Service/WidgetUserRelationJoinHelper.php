<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Resolves safe 1-hop same-tier `{prefix}mod_users_records` relation dimensions for widget aggregations.
 *
 * Supports keys shaped like `rel:user_id.structure_id`, `rel:user_id.profile_id`, `rel:user_id.company_id`,
 * `rel:user_id.account_type`, and `rel:user_id.is_mfa_enabled` with strict CBAC field checks and Helpdesk
 * `company_id` isolation.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetUserRelationJoinHelper
{
    private const array ALLOWED_FOREIGN_KEYS = ['user_id', 'owner', 'actor_id', 'created_by'];
    private const array FORBIDDEN_CREDENTIAL_COLUMNS = [
        'password', 'password_hash', 'mfa_secret', 'mfa_recovery_codes', 'two_factor_secret',
        'api_key', 'api_key_hash', 'token_hash', 'remember_token', 'reset_token_hash', 'unlock_token_hash', 'salt',
    ];
    private const array ALLOWED_USER_ATTRIBUTES = [
        'structure_id', 'profile_id', 'company_id', 'account_type', 'is_mfa_enabled', 'status', 'locale',
    ];

    public static function isUserRelationDimension(string $fieldKey): bool
    {
        return str_starts_with($fieldKey, 'rel:');
    }

    /**
     * Parses `rel:<fk>.<attr>` and returns `[fkColumn, userAttr]` or throws `InvalidArgumentException`.
     *
     * @return array{0: string, 1: string}
     */
    public static function parseDimensionKey(string $fieldKey): array
    {
        if (preg_match('/^rel:([a-z_]+)\.([a-z_]+)$/', $fieldKey, $m) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid user relation dimension "%s".', $fieldKey));
        }

        $fkCol = $m[1];
        $userAttr = $m[2];
        if (
            !in_array($fkCol, self::ALLOWED_FOREIGN_KEYS, true)
            || in_array($userAttr, self::FORBIDDEN_CREDENTIAL_COLUMNS, true)
            || !in_array($userAttr, self::ALLOWED_USER_ATTRIBUTES, true)
        ) {
            throw new InvalidArgumentException(sprintf('Disallowed user relation dimension "%s".', $fieldKey));
        }

        return [$fkCol, $userAttr];
    }

    /**
     * Builds a safe same-tier `LEFT JOIN` clause and grouping expression for `rel:<fk>.<attr>`.
     *
     * @param array<int, FieldMetadata> $fields
     * @return array{
     *     join_sql: string,
     *     expr: string,
     *     join_params: array<string, mixed>,
     *     target_attr: string,
     *     tier_prefix: string
     * }
     */
    public static function resolveJoinSpec(
        PDO $pdo,
        ModuleMetadata $module,
        array $fields,
        string $fieldKey,
        PermissionContext $context,
        ?PermissionGuard $guard,
    ): array {
        [$fkCol, $userAttr] = self::parseDimensionKey($fieldKey);
        if ($guard === null || !$guard->canField($context, $module->name, $fkCol, 'read')) {
            throw new InvalidArgumentException(sprintf('Access denied to relation column "%s".', $fkCol));
        }

        $hasFkField = array_any(
            $fields,
            static fn(FieldMetadata $f): bool => $f->fieldKey === $fkCol || $f->columnExpression === $fkCol
        );
        if (!$hasFkField && !SqlTableSchemaHelper::hasColumn($pdo, $module->tableName, $fkCol)) {
            throw new InvalidArgumentException(sprintf('Column "%s" does not exist on "%s".', $fkCol, $module->name));
        }

        $tierPrefix = self::resolveModuleTierPrefix($module);
        if (!self::isTargetUserAttributePermitted($tierPrefix, $userAttr, $context, $guard)) {
            throw new InvalidArgumentException(sprintf('Access denied to user attribute "%s".', $userAttr));
        }
        $usersTable = $tierPrefix . 'mod_users_records';
        $userCols = SqlTableSchemaHelper::getTableColumns($pdo, $usersTable);
        if (!isset($userCols[$userAttr])) {
            throw new InvalidArgumentException(
                sprintf('User attribute "%s" is unavailable in "%s".', $userAttr, $usersTable)
            );
        }

        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $quotedUsers = SqlIdentifierValidator::quote($usersTable);
        $joinConds = ["`_u_rel`.`id` = `{$safeAlias}`.`{$fkCol}`"];
        if (isset($userCols['special_access'])) {
            $joinConds[] = '`_u_rel`.`special_access` = 1';
        }
        $joinParams = [];
        if (
            $context->actorTierId === AppTier::from('helpdesk')->tierId()
            && $context->actorCompanyId !== null
            && $context->actorCompanyId > 0
            && isset($userCols['company_id'])
        ) {
            $joinConds[] = '`_u_rel`.`company_id` = :_urel_company_id';
            $joinParams[':_urel_company_id'] = $context->actorCompanyId;
        }

        return [
            'join_sql'    => "LEFT JOIN {$quotedUsers} AS `_u_rel` ON " . implode(' AND ', $joinConds),
            'expr'        => "`_u_rel`.`{$userAttr}`",
            'join_params' => $joinParams,
            'target_attr' => $userAttr,
            'tier_prefix' => $tierPrefix,
        ];
    }

    /**
     * Resolves display labels for grouped user attribute values in a single batch query.
     *
     * @param list<string> $rawValues
     * @return list<string>
     */
    public static function resolveBatchLabels(
        PDO $pdo,
        string $tierPrefix,
        string $targetAttr,
        array $rawValues,
        PermissionContext $context,
    ): array {
        $panelCoreProfileRecordsTable = AppTier::panel()->coreTable('profile_records');
        $lookup = match ($targetAttr) {
            'structure_id'   => self::fetchLookupMap($pdo, $tierPrefix . 'mod_structure_records', 'name', $rawValues),
            'profile_id'     => self::fetchLookupMap($pdo, $panelCoreProfileRecordsTable, 'label', $rawValues),
            'company_id'     => self::fetchCompanyMap($pdo, $tierPrefix, $rawValues, $context),
            'is_mfa_enabled' => ['1' => 'MFA Enabled', '0' => 'Password Only'],
            'account_type'   => ['b2b' => 'B2B', 'b2c' => 'B2C'],
            default          => [],
        };

        $labels = [];
        foreach ($rawValues as $raw) {
            $labels[] = $lookup[$raw] ?? $raw;
        }

        return $labels;
    }

    /**
     * @param list<string> $rawValues
     * @return array<string, string>
     */
    private static function fetchLookupMap(PDO $pdo, string $table, string $labelCol, array $rawValues): array
    {
        $ids = array_values(array_unique(array_filter($rawValues, static fn(string $v): bool => ctype_digit($v))));
        if ($ids === [] || !SqlTableSchemaHelper::hasColumn($pdo, $table, $labelCol)) {
            return [];
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $quotedCol = SqlIdentifierValidator::quote($labelCol);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT `id`, {$quotedCol} AS `lbl` FROM {$quotedTable} WHERE `id` IN ({$placeholders})");
        $stmt->execute(array_map('intval', $ids));
        /** @var list<array{id: int|string, lbl: string}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['id']] = (string) $row['lbl'];
        }

        return $map;
    }

    /**
     * @param list<string> $rawValues
     * @return array<string, string>
     */
    private static function fetchCompanyMap(
        PDO $pdo,
        string $tierPrefix,
        array $rawValues,
        PermissionContext $context,
    ): array {
        $ids = array_values(array_unique(array_filter($rawValues, static fn(string $v): bool => ctype_digit($v))));
        if ($context->actorTierId === AppTier::from('helpdesk')->tierId() && $context->actorCompanyId !== null) {
            $cid = $context->actorCompanyId;
            $ids = array_values(array_filter($ids, static fn(string $id): bool => (int) $id === $cid));
        }

        return self::fetchLookupMap($pdo, $tierPrefix . 'mod_companies_records', 'name', $ids);
    }

    private static function isTargetUserAttributePermitted(
        string $tierPrefix,
        string $userAttr,
        PermissionContext $context,
        PermissionGuard $guard,
    ): bool {
        $isPanel = AppTier::tryFromPrefix($tierPrefix)?->isControlPlane() === true;
        $candidates = $isPanel ? ['system_users', 'users'] : ['users'];
        foreach ($candidates as $usersMod) {
            if (
                $guard->canView($context, 'module', $usersMod)
                && $guard->canField($context, $usersMod, $userAttr, 'read')
            ) {
                return true;
            }
        }

        return false;
    }

    private static function resolveModuleTierPrefix(ModuleMetadata $module): string
    {
        $extracted = TierRegistry::extractTablePrefix($module->tableName);
        if ($extracted !== null) {
            return $extracted;
        }

        return (new TierPrefixResolver())->resolvePrefix();
    }
}
