<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\SharedEmailsAutocompleteRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;
use PDOStatement;

/**
 * SQL implementation searching tier contacts and users for UIType 7009 (`shared_emails`) autocomplete.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlSharedEmailsAutocompleteRepository implements SharedEmailsAutocompleteRepositoryInterface
{
    private const string COND_FAIL_CLOSED = '1 = 0';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function searchByQuery(
        string $query,
        int $limit = 10,
        ?PermissionContext $context = null,
        bool $includeContacts = true,
        bool $includeUsers = true
    ): array {
        $needle = trim($query);
        if (
            $context === null
            || !$context->isAuthenticated()
            || $this->permissionGuard === null
            || $needle === ''
            || (!$includeContacts && !$includeUsers)
        ) {
            return [];
        }

        $prefix = $this->resolveEffectivePrefix($context);
        $tier = TierRegistry::isValidPrefix((string) $prefix) ? AppTier::tryFromPrefix((string) $prefix) : null;
        if ($tier === null || $tier->hasCapability('storefront')) {
            return [];
        }

        $safeLimit = min(25, max(1, $limit));
        $pattern = SqlParameterSanitizer::likeContains($needle);
        $collected = [];

        if ($includeContacts) {
            $contactsTable = $prefix . 'mod_contacts_records';
            $this->collectFromTable($contactsTable, 'contact', $pattern, $safeLimit, $context, $tier, $collected);
        }
        if ($includeUsers && count($collected) < $safeLimit) {
            $usersTable = $prefix . 'mod_users_records';
            $this->collectFromTable($usersTable, 'user', $pattern, $safeLimit, $context, $tier, $collected);
        }

        return array_slice(array_values($collected), 0, $safeLimit);
    }

    private function resolveEffectivePrefix(?PermissionContext $context): string
    {
        if ($context !== null && $context->actorTierId > 0) {
            $tier = AppTier::tryFromTierId($context->actorTierId);
            if ($tier !== null) {
                return $tier->prefix();
            }
        }

        return $this->tablePrefix;
    }

    /**
     * @param array<string, array{first_name: string, last_name: string, email: string, source: string}> $collected
     */
    private function collectFromTable(
        string $tableName,
        string $source,
        string $likePattern,
        int $limit,
        ?PermissionContext $context,
        AppTier $tier,
        array &$collected
    ): void {
        if (
            !SqlIdentifierValidator::isValid($tableName)
            || !SqlTableSchemaHelper::tableExists($this->pdo, $tableName)
        ) {
            return;
        }

        [$scopeClause, $scopeParams, $allowed] = $this->buildIsolationClause($tableName, $source, $context, $tier);
        if (!$allowed) {
            return;
        }

        $safeTable = SqlIdentifierValidator::quote($tableName);
        $sql = sprintf(
            'SELECT `first_name`, `last_name`, `email` FROM %s '
            . "WHERE `special_access` = 1 AND `email` IS NOT NULL AND `email` != '' "
            . 'AND (`email` LIKE :q1 OR `first_name` LIKE :q2 OR `last_name` LIKE :q3)%s '
            . 'ORDER BY `last_name` ASC, `first_name` ASC LIMIT %d',
            $safeTable,
            $scopeClause,
            $limit
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            if (!$stmt instanceof PDOStatement) {
                return;
            }
            $params = [':q1' => $likePattern, ':q2' => $likePattern, ':q3' => $likePattern] + $scopeParams;
            $stmt->execute($params);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $email = strtolower(trim((string) ($row['email'] ?? '')));
                $isValid = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
                if ($isValid && !isset($collected[$email])) {
                    $collected[$email] = [
                        'first_name' => trim((string) ($row['first_name'] ?? '')),
                        'last_name'  => trim((string) ($row['last_name'] ?? '')),
                        'email'      => $email,
                        'source'     => $source,
                    ];
                }
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * @return array{0: string, 1: array<string, int>, 2: bool}
     */
    private function buildIsolationClause(
        string $tableName,
        string $source,
        ?PermissionContext $context,
        AppTier $tier
    ): array {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return [self::COND_FAIL_CLOSED, [], false];
        }
        $hasGlobalScope = $this->permissionGuard->canTool($context, 'global_directory_scope');
        if ($tier->hasCapability('company_isolation')) {
            return $this->buildHelpdeskIsolationClause($tableName, $context, $hasGlobalScope);
        }

        $isOwnerScopedContact = $source === 'contact'
            && $context->ownerScopeEnabled
            && !$hasGlobalScope
            && $context->actorTierId !== AppTier::from('panel')->tierId();
        $ownerSql = ' AND `owner` = :crmActorId';

        return match (true) {
            !$isOwnerScopedContact => ['', [], true],
            SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner') => [
                $ownerSql,
                [':crmActorId' => $context->actorUserId],
                true,
            ],
            default => [self::COND_FAIL_CLOSED, [], false],
        };
    }

    /**
     * @return array{0: string, 1: array<string, int>, 2: bool}
     */
    private function buildHelpdeskIsolationClause(
        string $tableName,
        PermissionContext $context,
        bool $hasGlobalScope = false,
    ): array {
        if ($context->actorCompanyId !== null && $context->actorCompanyId > 0) {
            $companySql = ' AND `company_id` = :hdCompanyId';
            return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'company_id')
                ? [$companySql, [':hdCompanyId' => $context->actorCompanyId], true]
                : [self::COND_FAIL_CLOSED, [], false];
        }

        return $hasGlobalScope ? ['', [], true] : [self::COND_FAIL_CLOSED, [], false];
    }
}
