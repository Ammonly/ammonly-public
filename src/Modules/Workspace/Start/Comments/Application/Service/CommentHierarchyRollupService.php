<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentHierarchyRollupRepositoryInterface;
use App\Modules\Workspace\Start\Comments\Infrastructure\Factory\CommentRepositoryFactory;
use Exception;

/**
 * Pure Application service resolving multi-level parent hierarchy rollup for comment references.
 *
 * Delegates all SQL queries to `CommentHierarchyRollupRepositoryInterface` (enforcing `special_access = 1`
 * and identifier quoting without hardcoded `'c_'` prefix defaults).
 *
 * @package App\Modules\Workspace\Start\Comments\Application\Service
 */
final readonly class CommentHierarchyRollupService implements CommentHierarchyRollupServiceInterface
{
    private const string MOD_COMPANIES = 'companies';
    private const string MOD_PARTNERS = 'partners';
    private const string MOD_CONTACTS = 'contacts';
    private const string MOD_PROJECTS = 'projects';
    private const string MOD_CONTRACTS = 'contracts';
    private const string MOD_TICKETS = 'tickets';
    private const string MOD_PROJECT_TASKS = 'project_tasks';
    private const string MOD_PROJECT_STAGES = 'project_stages';

    private CommentHierarchyRollupRepositoryInterface $repository;

    public function __construct(
        object $repositoryOrConnection,
        ?string $tablePrefix = null
    ) {
        $this->repository = CommentRepositoryFactory::createHierarchyRollupRepository(
            $repositoryOrConnection,
            $tablePrefix
        );
    }

    /**
     * Resolves upward hierarchy references based on target module and record ID.
     *
     * @return array{
     *     related_party_ref: string|null,
     *     company_id: int|null,
     *     partner_id: int|null,
     *     contact_id: int|null,
     *     process_ref: string|null,
     *     project_id: int|null,
     *     contract_id: int|null,
     *     subprocess_ref: string|null,
     *     ticket_id: int|null,
     *     task_id: int|null,
     *     stage_id: int|null
     * }
     */
    public function resolveHierarchy(string $module, int $recordId): array
    {
        $hierarchy = [
            'related_party_ref' => null,
            'company_id'        => null,
            'partner_id'        => null,
            'contact_id'        => null,
            'process_ref'       => null,
            'project_id'        => null,
            'contract_id'       => null,
            'subprocess_ref'    => null,
            'ticket_id'         => null,
            'task_id'           => null,
            'stage_id'          => null,
        ];

        try {
            match ($module) {
                self::MOD_COMPANIES      => $this->resolveCompany($recordId, $hierarchy),
                self::MOD_PARTNERS       => $this->resolvePartner($recordId, $hierarchy),
                self::MOD_CONTACTS       => $this->resolveContact($recordId, $hierarchy),
                self::MOD_PROJECTS       => $this->resolveProject($recordId, $hierarchy),
                self::MOD_CONTRACTS      => $this->resolveContract($recordId, $hierarchy),
                self::MOD_TICKETS        => $this->resolveTicket($recordId, $hierarchy),
                self::MOD_PROJECT_TASKS  => $this->resolveTask($recordId, $hierarchy),
                self::MOD_PROJECT_STAGES => $this->resolveStage($recordId, $hierarchy),
                default                  => null,
            };
        } catch (Exception $e) {
            error_log('[CommentHierarchyRollupService] Hierarchy resolution failed: ' . $e->getMessage());
        }

        return $hierarchy;
    }

    /** @param array<string, mixed> $h */
    private function resolveCompany(int $id, array &$h): void
    {
        $h['related_party_ref'] = self::MOD_COMPANIES . ':' . $id;
        $h['company_id'] = $id;
    }

    /** @param array<string, mixed> $h */
    private function resolvePartner(int $id, array &$h): void
    {
        $h['related_party_ref'] = self::MOD_PARTNERS . ':' . $id;
        $h['partner_id'] = $id;
    }

    /** @param array<string, mixed> $h */
    private function resolveContact(int $id, array &$h): void
    {
        $h['related_party_ref'] = self::MOD_CONTACTS . ':' . $id;
        $h['contact_id'] = $id;

        $orgValue = $this->repository->findContactOrganization($id);
        if ($orgValue !== null) {
            $parsed = PolymorphicRelationTransformer::parse($orgValue);
            if ($parsed !== null) {
                if ($parsed['module'] === self::MOD_COMPANIES) {
                    $h['company_id'] = $parsed['id'];
                } elseif ($parsed['module'] === self::MOD_PARTNERS) {
                    $h['partner_id'] = $parsed['id'];
                }
            } elseif (is_numeric($orgValue) && (int) $orgValue > 0) {
                $h['company_id'] = (int) $orgValue;
            }
        }

        if ($h['company_id'] === null && $h['partner_id'] === null) {
            $this->resolveContactFromBridge($id, $h);
        }
    }

    /** @param array<string, mixed> $h */
    private function resolveContactFromBridge(int $id, array &$h): void
    {
        $companyId = $this->repository->findContactBridgeCompanyId($id);
        if ($companyId !== null) {
            $h['company_id'] = $companyId;
            return;
        }

        $partnerId = $this->repository->findContactBridgePartnerId($id);
        if ($partnerId !== null) {
            $h['partner_id'] = $partnerId;
        }
    }

    /** @param array<string, mixed> $h */
    private function resolveProject(int $id, array &$h): void
    {
        $h['process_ref'] = self::MOD_PROJECTS . ':' . $id;
        $h['project_id'] = $id;

        $row = $this->repository->findProjectHierarchyRow($id);
        if ($row !== null) {
            $this->applyPartyFromRow($row, $h);
            if (!empty($row['contract_id'])) {
                $h['contract_id'] = (int) $row['contract_id'];
            }
            if (!empty($row['relation_ref']) && $h['related_party_ref'] === null) {
                $this->applyRelationRef((string) $row['relation_ref'], $h);
            }
        }
    }

    /** @param array<string, mixed> $h */
    private function resolveContract(int $id, array &$h): void
    {
        $h['process_ref'] = self::MOD_CONTRACTS . ':' . $id;
        $h['contract_id'] = $id;

        $row = $this->repository->findContractHierarchyRow($id);
        if ($row !== null) {
            $this->applyPartyFromRow($row, $h);
        }
    }

    /** @param array<string, mixed> $h */
    private function resolveTicket(int $id, array &$h): void
    {
        $h['subprocess_ref'] = self::MOD_TICKETS . ':' . $id;
        $h['ticket_id'] = $id;

        $row = $this->repository->findTicketHierarchyRow($id);
        if ($row === null) {
            return;
        }

        $this->applyPartyFromRow($row, $h);
        if (!empty($row['contract_id'])) {
            $h['contract_id'] = (int) $row['contract_id'];
            $h['process_ref'] = self::MOD_CONTRACTS . ':' . $row['contract_id'];
        }
    }

    /** @param array<string, mixed> $h */
    private function resolveTask(int $id, array &$h): void
    {
        $h['subprocess_ref'] = self::MOD_PROJECT_TASKS . ':' . $id;
        $h['task_id'] = $id;

        $row = $this->repository->findTaskHierarchyRow($id);
        if ($row === null) {
            return;
        }

        if (!empty($row['stage_id'])) {
            $h['stage_id'] = (int) $row['stage_id'];
        }
        if (!empty($row['project_id'])) {
            $this->resolveProject((int) $row['project_id'], $h);
        }
    }

    /** @param array<string, mixed> $h */
    private function resolveStage(int $id, array &$h): void
    {
        $h['subprocess_ref'] = self::MOD_PROJECT_STAGES . ':' . $id;
        $h['stage_id'] = $id;

        $projectId = $this->repository->findStageProjectId($id);
        if ($projectId !== null) {
            $this->resolveProject($projectId, $h);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $h
     */
    private function applyPartyFromRow(array $row, array &$h): void
    {
        if (!empty($row['company_id'])) {
            $h['company_id'] = (int) $row['company_id'];
            $h['related_party_ref'] = self::MOD_COMPANIES . ':' . $row['company_id'];
        } elseif (!empty($row['partner_id'])) {
            $h['partner_id'] = (int) $row['partner_id'];
            $h['related_party_ref'] = self::MOD_PARTNERS . ':' . $row['partner_id'];
        }

        if (!empty($row['contact_id'])) {
            $h['contact_id'] = (int) $row['contact_id'];
            if ($h['related_party_ref'] === null) {
                $h['related_party_ref'] = self::MOD_CONTACTS . ':' . $row['contact_id'];
            }
        }
    }

    /** @param array<string, mixed> $h */
    private function applyRelationRef(string $ref, array &$h): void
    {
        $parts = explode(':', $ref, 2);
        if (count($parts) === 2 && is_numeric($parts[1])) {
            $h['related_party_ref'] = $ref;
            if ($parts[0] === self::MOD_COMPANIES) {
                $h['company_id'] = (int) $parts[1];
            } elseif ($parts[0] === self::MOD_PARTNERS) {
                $h['partner_id'] = (int) $parts[1];
            }
        }
    }
}
