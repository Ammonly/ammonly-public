<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for reading parent hierarchy foreign keys of active target records.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Repository
 */
interface CommentHierarchyRollupRepositoryInterface
{
    /**
     * Reads active contact organization reference string or null if absent/deleted.
     */
    public function findContactOrganization(int $contactId): ?string;

    /**
     * Resolves first linked company ID from contact-company relation bridge table.
     */
    public function findContactBridgeCompanyId(int $contactId): ?int;

    /**
     * Resolves first linked partner ID from contact-partner relation bridge table.
     */
    public function findContactBridgePartnerId(int $contactId): ?int;

    /**
     * Loads active project hierarchy columns (`company_id`, `contract_id`, `relation_ref`).
     *
     * @return array<string, mixed>|null
     */
    public function findProjectHierarchyRow(int $projectId): ?array;

    /**
     * Loads active contract hierarchy columns (`company_id`, `contact_id`).
     *
     * @return array<string, mixed>|null
     */
    public function findContractHierarchyRow(int $contractId): ?array;

    /**
     * Loads active ticket hierarchy columns (`company_id`, `contract_id`).
     *
     * @return array<string, mixed>|null
     */
    public function findTicketHierarchyRow(int $ticketId): ?array;

    /**
     * Loads active project task hierarchy columns (`stage_id`, `project_id`).
     *
     * @return array<string, mixed>|null
     */
    public function findTaskHierarchyRow(int $taskId): ?array;

    /**
     * Loads active project stage parent project ID.
     */
    public function findStageProjectId(int $stageId): ?int;
}
