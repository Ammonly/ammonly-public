<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Newsletter\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\{CoOwnerSnapshotColumn, RecordSecurityRowReader};
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Newsletter\Domain\Repository\CrmNewsletterPartnerLookupRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation resolving CRM Contact and Company/Partner links by subscriber email.
 */
final readonly class SqlCrmNewsletterPartnerLookupRepository implements CrmNewsletterPartnerLookupRepositoryInterface
{
    private const string EMAIL_FILTER_SQL
        = 'WHERE `r`.`special_access` = 1 AND (LOWER(`r`.`email`) = :e1 OR LOWER(`r`.`secondary_email`) = :e2)';
    private const string FIRST_ID_LIMIT_SQL = ' ORDER BY `r`.`id` ASC LIMIT 1';
    private const string MODULE_COMPANIES = 'companies';
    private const string MODULE_PARTNERS = 'partners';
    private const string MODULE_CONTACTS = 'contacts';

    private string $tablePrefix;
    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?TierPrefixResolver $prefixResolver = null,
        private ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $resolved = $tablePrefix
            ?? ($prefixResolver ?? new TierPrefixResolver(AppTier::from('crm')))->resolvePrefix('newsletter');
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved);
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
    }

    public function findContactAndOrganizationByEmail(
        string $normalizedEmail,
        ?PermissionContext $context = null,
        ?object $permissionGuard = null
    ): ?array {
        $email = strtolower(trim($normalizedEmail));
        $activeGuard = $permissionGuard instanceof PermissionGuard ? $permissionGuard : $this->permissionGuard;
        if ($email === '' || $context === null || !$context->isAuthenticated() || $activeGuard === null) {
            return null;
        }

        try {
            $contact = $this->findActiveContactByEmail($email, $context, $activeGuard);

            return $contact !== null
                ? $this->enrichWithContactOrganizations($contact, $context, $activeGuard)
                : $this->findDirectOrganizationByEmail($email, $context, $activeGuard);
        } catch (PDOException $e) {
            error_log('[SqlCrmNewsletterPartnerLookupRepository] Lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    /** @return array{id: int, first_name: string, last_name: string, organizations: string}|null */
    private function findActiveContactByEmail(
        string $email,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): ?array {
        if (!$this->canViewModule($context, $guard, self::MODULE_CONTACTS)) {
            return null;
        }

        $rawTable = $this->tablePrefix . 'mod_contacts_records';
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $params = [':e1' => $email, ':e2' => $email];
        $scopeSql = $this->buildRecordScopeSql($rawTable, self::MODULE_CONTACTS, $context, $guard, $params);
        $extraCols = $this->resolveOwnershipColumnsSql($rawTable);

        $sql = 'SELECT `r`.`id`, `r`.`first_name`, `r`.`last_name`, `r`.`organizations`' . $extraCols . ' '
            . "FROM {$quotedTable} AS `r` "
            . self::EMAIL_FILTER_SQL
            . $scopeSql
            . self::FIRST_ID_LIMIT_SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            !is_array($row)
            || (int) ($row['id'] ?? 0) <= 0
            || !$this->isRowReadable($row, self::MODULE_CONTACTS, $context, $guard)
        ) {
            return null;
        }

        return [
            'id'            => (int) $row['id'],
            'first_name'    => trim((string) ($row['first_name'] ?? '')),
            'last_name'     => trim((string) ($row['last_name'] ?? '')),
            'organizations' => trim((string) ($row['organizations'] ?? '')),
        ];
    }

    /**
     * @param array{id: int, first_name: string, last_name: string, organizations: string} $contact
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }
     */
    private function enrichWithContactOrganizations(
        array $contact,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): array {
        $contactId = $contact['id'];
        $parsed = PolymorphicRelationTransformer::parse($contact['organizations']);
        $companyId = ($parsed['module'] ?? null) === self::MODULE_COMPANIES && (int) ($parsed['id'] ?? 0) > 0
            ? (int) $parsed['id']
            : null;
        $partnerId = ($parsed['module'] ?? null) === self::MODULE_PARTNERS && (int) ($parsed['id'] ?? 0) > 0
            ? (int) $parsed['id']
            : null;

        if ($companyId === null && $partnerId === null) {
            $companyId = $this->findFirstLinkedCompanyId($contactId);
            if ($companyId === null) {
                $partnerId = $this->findFirstLinkedPartnerId($contactId);
            }
        }

        if ($companyId !== null && !$this->isOrganizationAccessible(
            self::MODULE_COMPANIES, $companyId, $context, $guard
        )) {
            $companyId = null;
        }
        if ($partnerId !== null && !$this->isOrganizationAccessible(
            self::MODULE_PARTNERS, $partnerId, $context, $guard
        )) {
            $partnerId = null;
        }

        $ref = null;
        if ($companyId !== null) {
            $ref = self::MODULE_COMPANIES . ':' . $companyId;
        } elseif ($partnerId !== null) {
            $ref = self::MODULE_PARTNERS . ':' . $partnerId;
        }

        return [
            'contact_id'        => $contactId,
            'company_id'        => $companyId,
            'partner_id'        => $partnerId,
            'related_party_ref' => $ref,
            'first_name'        => $contact['first_name'],
            'last_name'         => $contact['last_name'],
        ];
    }

    private function findFirstLinkedCompanyId(int $contactId): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'rel_companies_contacts_records');
        $stmt = $this->pdo->prepare(
            "SELECT `company_id` FROM {$table} WHERE `contact_id` = :cid ORDER BY `company_id` ASC LIMIT 1"
        );
        $stmt->execute([':cid' => $contactId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    private function findFirstLinkedPartnerId(int $contactId): ?int
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'rel_partners_contacts_records');
        $stmt = $this->pdo->prepare(
            "SELECT `partner_id` FROM {$table} WHERE `contact_id` = :cid ORDER BY `partner_id` ASC LIMIT 1"
        );
        $stmt->execute([':cid' => $contactId]);
        $val = $stmt->fetchColumn();

        return $val !== false && (int) $val > 0 ? (int) $val : null;
    }

    /**
     * @return array{
     *     contact_id: ?int,
     *     company_id: ?int,
     *     partner_id: ?int,
     *     related_party_ref: ?string,
     *     first_name: string,
     *     last_name: string
     * }|null
     */
    private function findDirectOrganizationByEmail(
        string $email,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): ?array {
        $companyId = $this->queryDirectOrganizationId(self::MODULE_COMPANIES, $email, $context, $guard);
        if ($companyId !== null) {
            return [
                'contact_id'        => null,
                'company_id'        => $companyId,
                'partner_id'        => null,
                'related_party_ref' => self::MODULE_COMPANIES . ':' . $companyId,
                'first_name'        => '',
                'last_name'         => '',
            ];
        }

        $partnerId = $this->queryDirectOrganizationId(self::MODULE_PARTNERS, $email, $context, $guard);

        return $partnerId !== null ? [
            'contact_id'        => null,
            'company_id'        => null,
            'partner_id'        => $partnerId,
            'related_party_ref' => self::MODULE_PARTNERS . ':' . $partnerId,
            'first_name'        => '',
            'last_name'         => '',
        ] : null;
    }

    private function queryDirectOrganizationId(
        string $module,
        string $email,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): ?int {
        if (!$this->canViewModule($context, $guard, $module)) {
            return null;
        }
        $rawTable = $this->tablePrefix . 'mod_' . $module . '_records';
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $params = [':e1' => $email, ':e2' => $email];
        $scopeSql = $this->buildRecordScopeSql($rawTable, $module, $context, $guard, $params);
        $extraCols = $this->resolveOwnershipColumnsSql($rawTable);

        $stmt = $this->pdo->prepare(
            "SELECT `r`.`id`{$extraCols} FROM {$quotedTable} AS `r` "
            . self::EMAIL_FILTER_SQL
            . $scopeSql
            . self::FIRST_ID_LIMIT_SQL
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (is_array($row) && (int) ($row['id'] ?? 0) > 0 && $this->isRowReadable($row, $module, $context, $guard))
            ? (int) $row['id']
            : null;
    }

    private function isOrganizationAccessible(
        string $module,
        int $recordId,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): bool {
        if ($context === null || $guard === null) {
            return false;
        }
        if (!$this->canViewModule($context, $guard, $module)) {
            return false;
        }
        $rawTable = $this->tablePrefix . 'mod_' . $module . '_records';
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $params = [':id' => $recordId];
        $scopeSql = $this->buildRecordScopeSql($rawTable, $module, $context, $guard, $params);
        $extraCols = $this->resolveOwnershipColumnsSql($rawTable);
        $stmt = $this->pdo->prepare(
            "SELECT `r`.`id`{$extraCols} FROM {$quotedTable} AS `r` "
            . "WHERE `r`.`id` = :id AND `r`.`special_access` = 1{$scopeSql} LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $this->isRowReadable($row, $module, $context, $guard);
    }

    private function canViewModule(?PermissionContext $context, ?PermissionGuard $guard, string $module): bool
    {
        return $context !== null && $guard !== null && $guard->canView($context, $module, $module);
    }

    private function resolveOwnershipColumnsSql(string $rawTable): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $coOwners = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $rawTable, '`r`');
        $extra = [];
        foreach (RecordSecurityRowReader::SECURITY_COLUMNS as $col) {
            if ($col === 'id') {
                continue;
            }
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $extra[] = $coOwners;
            } elseif (isset($cols[$col])) {
                $extra[] = "`r`.`{$col}`";
            }
        }

        return $extra !== [] ? ', ' . implode(', ', $extra) : '';
    }

    /** @param array<string, mixed> $params */
    private function buildRecordScopeSql(
        string $rawTable,
        string $module,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        array &$params
    ): string {
        $cols = ($context !== null && $guard !== null)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable)
            : [];
        if ($context === null || $guard === null || !isset($cols['owner'])) {
            return '';
        }
        $modMeta = new ModuleMetadata(
            1, 'crud', $module, $module, '/' . $module, '', '', '1.0', true, '', $rawTable, 'r', 'id'
        );
        if (!$guard->shouldApplyOwnerScope($modMeta, $context)) {
            return '';
        }
        $hasAccessTable = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'core_access_user_owners') !== [];
        if (!$hasAccessTable) {
            $params[':nl_owner_uid'] = $context->actorUserId;
        }

        return $hasAccessTable
            ? ' AND ' . $this->securityFilterBuilder->buildOwnerCondition($modMeta, $context, $params)
            : ' AND `r`.`owner` = :nl_owner_uid';
    }

    /** @param array<string, mixed> $row */
    private function isRowReadable(
        array $row,
        string $module,
        ?PermissionContext $context,
        ?PermissionGuard $guard
    ): bool {
        if ($context === null || $guard === null) {
            return false;
        }

        return $guard->canRecord($context, $row + ['module' => $module, 'module_name' => $module], 'read');
    }
}
