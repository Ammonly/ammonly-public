<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Association;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\EmailContextEntityLookupRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlEmailContextEntityLookupRepository;
use PDO;

/**
 * Resolves CRM process and subprocess entities (Ticket, Task, Project, Contract, Opportunity) across tiers.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Association
 */
final readonly class EmailContextProcessResolver
{
    private const string ROUTE_TICKETS = '/tickets/';
    private const string ROUTE_CONTRACTS = '/contracts/';
    private const string ROUTE_PROJECTS = '/projects/';
    private const string ROUTE_TASKS = '/project-tasks/';
    private const string ROUTE_OPPORTUNITIES = '/opportunities/';

    private EmailPrefixMatchService $prefixMatcher;
    private EmailContextEntityLookupRepositoryInterface $lookupRepo;

    public function __construct(
        PDO $pdo,
        ?string $tablePrefix = null,
        ?EmailPrefixMatchService $prefixMatcher = null,
        ?EmailContextEntityLookupRepositoryInterface $lookupRepo = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolvePrefix();
        $this->prefixMatcher = $prefixMatcher ?? new EmailPrefixMatchService($pdo, $resolvedPrefix);
        $this->lookupRepo = $lookupRepo ?? new SqlEmailContextEntityLookupRepository($pdo, $resolvedPrefix);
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
        string $textBody = '',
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

        return !empty($subprocess['contract_id'])
            ? $this->fetchContractRecord((int) $subprocess['contract_id'])
            : null;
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
        $row = $this->lookupRepo->findLatestCompanyTicket($companyId);
        if ($row === null) {
            return null;
        }

        return [
            'id'          => $row['id'],
            'type'        => 'ticket',
            'name'        => $row['ticket_no'] . ' ' . $row['subject'],
            'url'         => self::ROUTE_TICKETS . $row['id'],
            'contract_id' => $row['contract_id'],
            'project_id'  => null,
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function resolveCompanyProjectOrContract(int $companyId): ?array
    {
        $row = $this->lookupRepo->findLatestCompanyProjectOrContract($companyId);
        if ($row === null) {
            return null;
        }
        $baseRoute = $row['type'] === 'project' ? self::ROUTE_PROJECTS : self::ROUTE_CONTRACTS;

        return [
            'id'   => $row['id'],
            'type' => $row['type'],
            'name' => $row['name'],
            'url'  => $baseRoute . $row['id'],
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string, contract_id: ?int, project_id: ?int}|null
     */
    public function fetchTicketRecord(int $id): ?array
    {
        $row = $this->lookupRepo->findEntityRecordById('ticket', $id);
        if ($row === null) {
            return null;
        }

        return [
            'id'          => (int) $row['id'],
            'type'        => 'ticket',
            'name'        => ((string) ($row['ticket_no'] ?? '')) . ' ' . ((string) ($row['subject'] ?? '')),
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
        $row = $this->lookupRepo->findEntityRecordById('task', $id);
        if ($row === null) {
            return null;
        }
        $no = !empty($row['internal_number']) ? ((string) $row['internal_number']) . ' ' : '';

        return [
            'id'          => (int) $row['id'],
            'type'        => 'task',
            'name'        => $no . ((string) ($row['task_name'] ?? '')),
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
        $row = $this->lookupRepo->findEntityRecordById('project', $id);
        if ($row === null) {
            return null;
        }

        return [
            'id'   => (int) $row['id'],
            'type' => 'project',
            'name' => (string) ($row['project_name'] ?? ''),
            'url'  => self::ROUTE_PROJECTS . $id,
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchContractRecord(int $id): ?array
    {
        $row = $this->lookupRepo->findEntityRecordById('contract', $id);
        if ($row === null) {
            return null;
        }
        $no = !empty($row['contract_no']) ? ((string) $row['contract_no']) . ' ' : '';

        return [
            'id'   => (int) $row['id'],
            'type' => 'contract',
            'name' => $no . ((string) ($row['contract_name'] ?? '')),
            'url'  => self::ROUTE_CONTRACTS . $id,
        ];
    }

    /**
     * @return array{id: int, type: string, name: string, url: string}|null
     */
    public function fetchOpportunityRecord(int $id): ?array
    {
        $row = $this->lookupRepo->findEntityRecordById('opportunity', $id);
        if ($row === null) {
            return null;
        }
        $no = !empty($row['opportunity_number']) ? ((string) $row['opportunity_number']) . ' ' : '';

        return [
            'id'   => (int) $row['id'],
            'type' => 'opportunity',
            'name' => $no . ((string) ($row['subject'] ?? '')),
            'url'  => self::ROUTE_OPPORTUNITIES . $id,
        ];
    }
}
