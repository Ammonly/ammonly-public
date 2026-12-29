<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailVcardContactImporterInterface;
use DomainException;
use PDO;

/**
 * SQL implementation importing vCard (.vcf) contacts into tier-scoped Contacts records.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Repository
 */
final readonly class SqlWebmailVcardContactImporter implements WebmailVcardContactImporterInterface
{
    private AppTier $activeTier;
    private PermissionGuard $permissionGuard;

    public function __construct(
        private PDO $pdo,
        ?AppTier $activeTier = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->activeTier = $activeTier ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolveTier();
        $prefix = $this->activeTier->prefix();
        $this->permissionGuard = $permissionGuard ?? new PermissionGuard(
            new \App\Core\Access\Infrastructure\Repository\SqlAccessRepository($this->pdo, tablePrefix: $prefix),
            new \App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository(
                $this->pdo,
                tablePrefix: $prefix
            )
        );
    }

    /** {@inheritdoc} */
    public function importContact(
        array $vcardData,
        int $actorUserId,
        ?PermissionContext $context = null
    ): array {
        if (
            $context === null
            || !$context->isAuthenticated()
            || !$this->permissionGuard->canAction($context, 'create', 'contacts')
        ) {
            throw new DomainException('Access denied: permission to create contacts is required.');
        }

        $rawTable = $this->activeTier->moduleTable('contacts');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        if ($cols === []) {
            throw new DomainException('Contacts module is unavailable in this tier.');
        }

        $table = SqlIdentifierValidator::quote($rawTable);
        $email = strtolower(trim($vcardData['email'] ?? ''));
        $firstName = trim($vcardData['first_name'] ?? 'Contact') ?: 'Contact';
        $lastName = trim($vcardData['last_name'] ?? '');
        $fullName = trim($vcardData['full_name'] ?? trim($firstName . ' ' . $lastName));

        $existing = $this->findAccessibleExistingContact($rawTable, $table, $cols, $email, $fullName, $context);
        if ($existing !== null) {
            return $existing;
        }

        return $this->insertContactRecord(
            $table,
            $cols,
            $vcardData,
            $firstName,
            $lastName,
            $fullName,
            $actorUserId
        );
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{id: int, created: bool, name: string}|null
     */
    private function findAccessibleExistingContact(
        string $rawTable,
        string $table,
        array $cols,
        string $email,
        string $fullName,
        PermissionContext $context
    ): ?array {
        if ($email === '' || !isset($cols['email'])) {
            return null;
        }
        $accessSql = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $findStmt = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `email` = :email{$accessSql} LIMIT 1");
        $findStmt->execute([':email' => $email]);
        $foundId = (int) $findStmt->fetchColumn();
        $findStmt->closeCursor();
        $existing = $foundId > 0
            ? (new RecordSecurityRowReader())->fetch($this->pdo, $rawTable, $foundId, ['formatted_name'])
            : null;
        if ($existing === null) {
            return null;
        }
        if (!$this->permissionGuard->canRecord($context, $existing + ['module_name' => 'contacts'], 'read')) {
            throw new DomainException('A contact with this email address already exists.');
        }

        return [
            'id'      => $foundId,
            'created' => false,
            'name'    => (string) (($existing['formatted_name'] ?? '') ?: $fullName),
        ];
    }

    /**
     * @param array<string, mixed>  $cols
     * @param array<string, string> $vcardData
     * @return array{id: int, created: bool, name: string}
     */
    private function insertContactRecord(
        string $table,
        array $cols,
        array $vcardData,
        string $firstName,
        string $lastName,
        string $fullName,
        int $actorUserId
    ): array {
        $email = strtolower(trim($vcardData['email'] ?? ''));
        $phone = trim($vcardData['phone'] ?? '');
        $jobTitle = trim($vcardData['title'] ?? '');
        $org = trim($vcardData['org'] ?? '');

        $candidates = [
            'first_name'     => mb_substr($firstName, 0, 120, 'UTF-8'),
            'last_name'      => mb_substr($lastName, 0, 120, 'UTF-8'),
            'formatted_name' => mb_substr($fullName, 0, 200, 'UTF-8'),
            'job_title'      => $jobTitle !== '' ? mb_substr($jobTitle, 0, 150, 'UTF-8') : null,
            'phone'          => $phone !== '' ? mb_substr($phone, 0, 64, 'UTF-8') : null,
            'email'          => $email !== '' ? mb_substr($email, 0, 190, 'UTF-8') : null,
            'description'    => $org !== '' ? 'Organization (vCard): ' . $org : null,
            'owner'          => max(1, $actorUserId),
            'created_by'     => max(1, $actorUserId),
            'special_access' => 1,
        ];

        $colNames = [];
        $placeholders = [];
        $params = [];
        foreach ($candidates as $col => $val) {
            if (isset($cols[$col])) {
                $colNames[] = "`{$col}`";
                $placeholders[] = ':' . $col;
                $params[':' . $col] = $val;
            }
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $colNames),
            implode(', ', $placeholders)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return [
            'id'      => (int) $this->pdo->lastInsertId(),
            'created' => true,
            'name'    => $fullName,
        ];
    }
}
