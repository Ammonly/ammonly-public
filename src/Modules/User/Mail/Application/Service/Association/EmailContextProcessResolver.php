<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves and queries CRM process/subprocess entities
 * (Ticket, Task, Project, Contract, Opportunity) across tiers (p_, h_, c_).
 *
 * @package App\Modules\Mail\Application\Service\Association
 */
final readonly class EmailContextProcessResolver
{
    private const string ROUTE_TICKETS = '/tickets/';
    private const string ROUTE_CONTRACTS = '/contracts/';
    private const string ROUTE_PROJECTS = '/projects/';
    private const string ROUTE_TASKS = '/project-tasks/';
    private const string ROUTE_OPPORTUNITIES = '/opportunities/';

    private EmailPrefixMatchService $prefixMatcher;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?EmailPrefixMatchService $prefixMatcher = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(AppTier::from('helpdesk')))->resolvePrefix();
        $this->prefixMatcher = $prefixMatcher ?? new EmailPrefixMatchService($this->pdo, $this->tablePrefix);
    }

    /**
     * @return array{id: int, type: string, name: string, url: string, contract_id?: ?int, project_id?: ?int}|null
     */
    public function resolveSubprocess(string $subject, string $textBody, ?int $companyId): ?array
    {
        $content = $subject . "\n" . $textBody;
        $match = $this->prefixMatcher->matchTicketByPrefix($content)
            ?? $this->prefixMatcher->matchTaskByPrefix($content);
        if ($match !== null) {
            return $match;
        }

        return ($companyId !== null && $companyId > 0)
            ? $this->resolveLatestCompanyTicket($companyId)
            : null;
    }

    /**
     * @param array<string, mixed>|null $subprocess
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function resolveProcess(
        ?array $subprocess,
        ?int $companyId,
        string $subject = '',
        string $textBody = ''
    ): ?array {
        $proc = $this->resolveProcessFromSubprocess($subprocess);
        if ($proc !== null) {
            return $proc;
        }

        if ($subject !== '' || $textBody !== '') {
            $contentMatch = $this->resolveProcessFromContent($subject . "\n" . $textBody);
            if ($contentMatch !== null) {
                return $contentMatch;
            }
        }

        return ($companyId !== null && $companyId > 0)
            ? $this->resolveCompanyProjectOrContract($companyId)
            : null;
    }

    /**
     * @param array<string, mixed>|null $subprocess
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function resolveProcessFromSubprocess(?array $subprocess): ?array
    {
        if (!empty($subprocess['project_id'])) {
            $project = $this->fetchProjectRecord((int) $subprocess['project_id']);
            if ($project !== null) {
                return $project;
            }
        }

        if (!empty($subprocess['contract_id'])) {
            return $this->fetchContractRecord((int) $subprocess['contract_id']);
        }

        return null;
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function resolveProcessFromContent(string $content): ?array
    {
        return $this->prefixMatcher->matchProjectByPrefix($content)
            ?? $this->prefixMatcher->matchContractByPrefix($content)
            ?? $this->prefixMatcher->matchOpportunityByPrefix($content);
    }

    /**
     * @return array{id: int, type: string, name: string, url: string, contract_id: ?int, project_id: ?int}|null
     */
    public function resolveLatestCompanyTicket(int $companyId): ?array
    {
        $tckTable = $this->tablePrefix . 'mod_tickets_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `ticket_no`, `subject`, `contract_id` FROM `{$tckTable}` "
            . "WHERE `company_id` = :cid ORDER BY `id` DESC LIMIT 1"
        );
        $stmt->execute([':cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            $id = (int) $row['id'];
            return [
                'id'          => $id,
                'type'        => 'ticket',
                'name'        => $row['ticket_no'] . ' ' . $row['subject'],
                'url'         => self::ROUTE_TICKETS . $id,
                'contract_id' => !empty($row['contract_id']) ? (int) $row['contract_id'] : null,
                'project_id'  => null,
            ];
        }

        return null;
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function resolveCompanyProjectOrContract(int $companyId): ?array
    {
        $prjTable = $this->tablePrefix . 'mod_projects_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `project_name` FROM `{$prjTable}` WHERE `company_id` = :cid "
            . "ORDER BY `id` DESC LIMIT 1"
        );
        $stmt->execute([':cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            $id = (int) $row['id'];
            return [
                'id'   => $id,
                'type' => 'project',
                'name' => (string) $row['project_name'],
                'url'  => self::ROUTE_PROJECTS . $id,
            ];
        }

        $ctrTable = $this->tablePrefix . 'mod_contracts_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `contract_name`, `contract_no` FROM `{$ctrTable}` WHERE `company_id` = :cid "
            . "ORDER BY `id` DESC LIMIT 1"
        );
        $stmt->execute([':cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            $id = (int) $row['id'];
            $no = !empty($row['contract_no']) ? $row['contract_no'] . ' ' : '';
            return [
                'id'   => $id,
                'type' => 'contract',
                'name' => $no . (string) $row['contract_name'],
                'url'  => self::ROUTE_CONTRACTS . $id,
            ];
        }

        return null;
    }

    /**
     * @return array{id: int, type: string, name: string, url: string, contract_id: ?int, project_id: ?int}|null
     */
    public function fetchTicketRecord(int $id): ?array
    {
        $table = $this->tablePrefix . 'mod_tickets_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `ticket_no`, `subject`, `contract_id` FROM `{$table}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'id'          => (int) $row['id'],
            'type'        => 'ticket',
            'name'        => $row['ticket_no'] . ' ' . $row['subject'],
            'url'         => self::ROUTE_TICKETS . $id,
            'contract_id' => !empty($row['contract_id']) ? (int) $row['contract_id'] : null,
            'project_id'  => null,
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string, project_id: ?int, contract_id: ?int}|null
     */
    public function fetchTaskRecord(int $id): ?array
    {
        $table = $this->tablePrefix . 'mod_project_tasks_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `internal_number`, `task_name`, `project_id` FROM `{$table}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $no = !empty($row['internal_number']) ? $row['internal_number'] . ' ' : '';
        return [
            'id'          => (int) $row['id'],
            'type'        => 'task',
            'name'        => $no . (string) $row['task_name'],
            'url'         => self::ROUTE_TASKS . $id,
            'project_id'  => !empty($row['project_id']) ? (int) $row['project_id'] : null,
            'contract_id' => null,
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchProjectRecord(int $id): ?array
    {
        $table = $this->tablePrefix . 'mod_projects_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `project_name` FROM `{$table}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'id'   => (int) $row['id'],
            'type' => 'project',
            'name' => (string) $row['project_name'],
            'url'  => self::ROUTE_PROJECTS . $id,
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchContractRecord(int $id): ?array
    {
        $table = $this->tablePrefix . 'mod_contracts_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `contract_name`, `contract_no` FROM `{$table}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $no = !empty($row['contract_no']) ? $row['contract_no'] . ' ' : '';
        return [
            'id'   => (int) $row['id'],
            'type' => 'contract',
            'name' => $no . (string) $row['contract_name'],
            'url'  => self::ROUTE_CONTRACTS . $id,
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchOpportunityRecord(int $id): ?array
    {
        $table = $this->tablePrefix . 'mod_opportunities_records';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `opportunity_number`, `subject` FROM `{$table}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $no = !empty($row['opportunity_number']) ? $row['opportunity_number'] . ' ' : '';
        return [
            'id'   => (int) $row['id'],
            'type' => 'opportunity',
            'name' => $no . (string) $row['subject'],
            'url'  => self::ROUTE_OPPORTUNITIES . $id,
        ];
    }
}
