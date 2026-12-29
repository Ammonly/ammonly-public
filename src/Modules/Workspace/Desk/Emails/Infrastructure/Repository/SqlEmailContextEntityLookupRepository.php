<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailContextEntityLookupRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation resolving CRM party and process entities for Webmail contextual linking.
 */
final readonly class SqlEmailContextEntityLookupRepository implements EmailContextEntityLookupRepositoryInterface
{
    private const array ENTITY_SPECS = [
        'company'     => ['mod_companies_records', '`id`, `name`', true],
        'partner'     => ['mod_partners_records', '`id`, `name`, `email`', true],
        'contact'     => ['mod_contacts_records', '`id`, `first_name`, `last_name`, `email`', true],
        'ticket'      => ['mod_tickets_records', '`id`, `ticket_no`, `subject`, `contract_id`', false],
        'task'        => ['mod_project_tasks_records', '`id`, `internal_number`, `task_name`, `project_id`', false],
        'project'     => ['mod_projects_records', '`id`, `project_name`', false],
        'contract'    => ['mod_contracts_records', '`id`, `contract_name`, `contract_no`', false],
        'opportunity' => ['mod_opportunities_records', '`id`, `opportunity_number`, `subject`', false],
    ];

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public function findContactByEmails(array $addresses): ?array
    {
        if ($addresses === []) {
            return null;
        }
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_contacts_records');
        $sql = "SELECT `id`, `first_name`, `last_name`, `email` FROM {$table} "
            . 'WHERE (`email` = :e1 OR `secondary_email` = :e2) AND `special_access` = 1 LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        foreach ($addresses as $email) {
            $stmt->execute([':e1' => $email, ':e2' => $email]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $emailVal = (string) ($row['email'] ?? '');
                $fullName = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));

                return [
                    'id'    => (int) $row['id'],
                    'name'  => $fullName !== '' ? $fullName : $emailVal,
                    'email' => $emailVal,
                ];
            }
        }

        return null;
    }

    public function findLinkedCompanyForContact(int $contactId): ?array
    {
        $cmpTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_companies_records');
        $relTable = SqlIdentifierValidator::quote($this->tablePrefix . 'rel_companies_contacts_records');
        $sql = "SELECT c.`id`, c.`name` FROM {$relTable} r "
            . "JOIN {$cmpTable} c ON c.`id` = r.`company_id` WHERE r.`contact_id` = :cid LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':cid' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return ['id' => (int) $row['id'], 'name' => (string) ($row['name'] ?? '')];
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    public function findPartyByExactEmails(string $partyType, array $addresses): ?array
    {
        $filtered = array_values(array_unique(array_filter(array_map('trim', $addresses))));
        if ($filtered === [] || !in_array($partyType, ['company', 'partner'], true)) {
            return null;
        }
        $isPartner = $partyType === 'partner';
        $table = SqlIdentifierValidator::quote(
            $this->tablePrefix . ($isPartner ? 'mod_partners_records' : 'mod_companies_records')
        );
        $ph = implode(',', array_fill(0, count($filtered), '?'));
        $sql = $isPartner
            ? "SELECT `id`, `name`, `email`, `secondary_email` FROM {$table} "
                . "WHERE (`email` IN ({$ph}) OR `secondary_email` IN ({$ph})) "
                . 'AND (`special_access` IS NULL OR `special_access` = 1)'
            : "SELECT `id`, `name`, `email` FROM {$table} WHERE `email` IN ({$ph})";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($isPartner ? [...$filtered, ...$filtered] : $filtered);

            return $this->matchFirstIndexedPartyRow($stmt, $addresses, $isPartner);
        } catch (Exception $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    public function findPartyByDomains(string $partyType, array $domains): ?array
    {
        if ($domains === [] || !in_array($partyType, ['company', 'partner'], true)) {
            return null;
        }
        $table = SqlIdentifierValidator::quote(
            $this->tablePrefix . ($partyType === 'partner' ? 'mod_partners_records' : 'mod_companies_records')
        );
        $sql = "SELECT `id`, `name`, `email`, `domains` FROM {$table} "
            . 'WHERE (`domains` LIKE :likeJson OR `domains` LIKE :likePlain OR `email` LIKE :likeEmail) '
            . 'AND `special_access` = 1 ORDER BY `id` ASC LIMIT 25';

        try {
            $stmt = $this->pdo->prepare($sql);
            foreach ($domains as $dom) {
                $matched = $this->probeSingleDomain($stmt, $dom);
                if ($matched !== null) {
                    return $matched;
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    public function findEntityRecordById(string $entityType, int $id): ?array
    {
        $spec = self::ENTITY_SPECS[$entityType] ?? null;
        if ($spec === null || $id <= 0) {
            return null;
        }
        [$suffix, $cols, $requireSpecialAccess] = $spec;
        $table = SqlIdentifierValidator::quote($this->tablePrefix . $suffix);
        $accessSql = $requireSpecialAccess ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$table} WHERE `id` = :id{$accessSql} LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findLatestCompanyTicket(int $companyId): ?array
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tickets_records');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `ticket_no`, `subject`, `contract_id` FROM {$table} "
            . 'WHERE `company_id` = :cid ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([':cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'          => (int) $row['id'],
            'ticket_no'   => (string) ($row['ticket_no'] ?? ''),
            'subject'     => (string) ($row['subject'] ?? ''),
            'contract_id' => !empty($row['contract_id']) ? (int) $row['contract_id'] : null,
        ];
    }

    public function findLatestCompanyProjectOrContract(int $companyId): ?array
    {
        $prjTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_projects_records');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `project_name` FROM {$prjTable} WHERE `company_id` = :cid ORDER BY `id` DESC LIMIT 1"
        );
        $stmt->execute([':cid' => $companyId]);
        $prjRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($prjRow)) {
            return [
                'id'   => (int) $prjRow['id'],
                'type' => 'project',
                'name' => (string) ($prjRow['project_name'] ?? ''),
            ];
        }

        $ctrTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_contracts_records');
        $ctrStmt = $this->pdo->prepare(
            "SELECT `id`, `contract_name`, `contract_no` FROM {$ctrTable} "
            . 'WHERE `company_id` = :cid ORDER BY `id` DESC LIMIT 1'
        );
        $ctrStmt->execute([':cid' => $companyId]);
        $ctrRow = $ctrStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ctrRow)) {
            return null;
        }
        $no = !empty($ctrRow['contract_no']) ? ((string) $ctrRow['contract_no']) . ' ' : '';

        return [
            'id'   => (int) $ctrRow['id'],
            'type' => 'contract',
            'name' => $no . ((string) ($ctrRow['contract_name'] ?? '')),
        ];
    }

    /**
     * @param array<string> $addresses
     * @return array{id: int, name: string, email: string}|null
     */
    private function matchFirstIndexedPartyRow(\PDOStatement $stmt, array $addresses, bool $includeSecondary): ?array
    {
        $cols = $includeSecondary ? ['email', 'secondary_email'] : ['email'];
        $indexed = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($cols as $col) {
                $addr = strtolower(trim((string) ($row[$col] ?? '')));
                if ($addr !== '') {
                    $indexed[$addr] = $row;
                }
            }
        }
        foreach ($addresses as $email) {
            $matched = $indexed[strtolower(trim($email))] ?? null;
            if ($matched !== null) {
                $rawName = trim((string) ($matched['name'] ?? ''));
                $rawEmail = (string) ($matched['email'] ?? '');

                return [
                    'id'    => (int) $matched['id'],
                    'name'  => $rawName !== '' ? $rawName : $rawEmail,
                    'email' => $rawEmail,
                ];
            }
        }

        return null;
    }

    /**
     * @return array{id: int, name: string, email: string, matched_domain: string}|null
     */
    private function probeSingleDomain(\PDOStatement $stmt, string $domain): ?array
    {
        $cleanDomain = strtolower(trim($domain));
        $escaped = SqlParameterSanitizer::escapeLikeWildcards($cleanDomain);
        if ($escaped === '') {
            return null;
        }
        $stmt->execute([
            ':likeJson'  => '%"' . $escaped . '"%',
            ':likePlain' => '%' . $escaped . '%',
            ':likeEmail' => '%@' . $escaped,
        ]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row) && $this->matchesExactDomain($row, $cleanDomain)) {
                return [
                    'id'             => (int) $row['id'],
                    'name'           => (string) ($row['name'] ?? ''),
                    'email'          => (string) ($row['email'] ?? ''),
                    'matched_domain' => $domain,
                ];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function matchesExactDomain(array $row, string $targetDomain): bool
    {
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        if ($email !== '' && str_ends_with($email, '@' . $targetDomain)) {
            return true;
        }
        $rawDomains = (string) ($row['domains'] ?? '');
        $decoded = $rawDomains !== '' ? json_decode($rawDomains, true) : null;
        $tokens = is_array($decoded) ? $decoded : preg_split('/[\s,;]+/', $rawDomains);
        foreach (is_array($tokens) ? $tokens : [] as $token) {
            if (is_string($token) && strtolower(trim($token)) === $targetDomain) {
                return true;
            }
        }

        return false;
    }
}
