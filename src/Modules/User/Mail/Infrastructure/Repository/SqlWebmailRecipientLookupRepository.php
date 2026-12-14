<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Domain\Repository\WebmailRecipientLookupRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL persistence implementation of WebmailRecipientLookupRepositoryInterface
 * scoped strictly to active tier tables and `special_access = 1`.
 *
 * @package App\Modules\Mail\Infrastructure\Repository
 */
final readonly class SqlWebmailRecipientLookupRepository implements WebmailRecipientLookupRepositoryInterface
{
    private AppTier $activeTier;
    private PermissionGuard $permissionGuard;

    public function __construct(
        private PDO $pdo,
        ?AppTier $activeTier = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->activeTier = $activeTier ?? (new TierPrefixResolver(AppTier::from('crm')))->resolveTier();
        $prefix = $this->activeTier->prefix();
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(
            new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository($this->pdo, tablePrefix: $prefix),
            new \App\Modules\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $this->pdo,
                tablePrefix: $prefix
            )
        );
    }

    /**
     * {@inheritdoc}
     */
    public function resolveBulkModuleEmails(
        string $module,
        array $recordIds,
        ?PermissionContext $context = null
    ): array {
        $cleanModule = strtolower(trim($module));
        $table = $this->resolveModuleTable($cleanModule);
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $recordIds),
            static fn(int $id): bool => $id > 0
        )));
        if (
            $ids === []
            || $table === null
            || $context === null
            || !$context->isAuthenticated()
            || !$this->permissionGuard->canView($context, $cleanModule, $cleanModule)
        ) {
            return [];
        }

        try {
            $rows = $this->queryModuleEmailRows($table, $cleanModule, $ids);

            return $this->extractAuthorizedEmails($rows, $cleanModule, $context);
        } catch (Exception $e) {
            error_log('[SqlWebmailRecipientLookupRepository] resolveBulkModuleEmails error: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function queryModuleEmailRows(string $table, string $cleanModule, array $ids): array
    {
        $params = [];
        $placeholders = [];
        foreach ($ids as $idx => $id) {
            $key = ':id_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $inClause = implode(', ', $placeholders);
        $selectCols = $this->resolveSelectColumns($table, $cleanModule);
        $lifecycleCond = $cleanModule === 'users'
            ? "AND (`status` = 'active' OR `status` IS NULL)"
            : 'AND `special_access` = 1';

        $sql = "SELECT {$selectCols} FROM `{$table}` WHERE `id` IN ({$inClause}) "
            . "{$lifecycleCond} AND `email` IS NOT NULL AND `email` != ''";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $rows = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function resolveSelectColumns(string $table, string $cleanModule): string
    {
        if ($cleanModule === 'users') {
            return '`id`, `email`';
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'owner')
            ? '`id`, `email`, `owner`, `special_access`'
            : '`id`, `email`, `special_access`';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function extractAuthorizedEmails(array $rows, string $cleanModule, PermissionContext $context): array
    {
        $emails = [];
        foreach ($rows as $row) {
            $canRead = $cleanModule === 'users'
                || $this->permissionGuard->canRecord($context, $row + ['module_name' => $cleanModule], 'read');
            $rawEmail = $canRead ? trim((string) ($row['email'] ?? '')) : '';
            if ($rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $rawEmail;
            }
        }

        return array_values(array_unique($emails));
    }

    private function resolveModuleTable(string $module): ?string
    {
        return match ($module) {
            'contacts', 'companies', 'partners', 'leads' => $this->activeTier->moduleTable($module),
            'users' => $this->activeTier->usersTable(),
            default => null,
        };
    }
}
