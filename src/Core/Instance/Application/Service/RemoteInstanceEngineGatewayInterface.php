<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Instance\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Grid\GridRequest;
use App\Core\Instance\Domain\Model\UserInstance;

/**
 * Remote Instance Engine Gateway Interface.
 *
 * Facade contract for querying and modifying module records on remote user instances via REST API.
 *
 * @package App\Core\Instance\Application\Service
 */
interface RemoteInstanceEngineGatewayInterface
{
    /**
     * Fetches complete module schema (module metadata, fields, filters, picklists) from remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @return array<string, mixed> Module schema data array.
     */
    public function fetchSchema(UserInstance $instance, string $moduleName): array;

    /**
     * Fetches field definitions for a module from remote instance.
     *
     * @param UserInstance $instance       Target user instance.
     * @param string|int     $moduleNameOrId Module machine name or numeric ID.
     * @return array<string, mixed> Fields response data array.
     */
    public function fetchFields(UserInstance $instance, string|int $moduleNameOrId): array;

    /**
     * Fetches paginated DataGrid list rows and total counts from remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @param GridRequest    $request    Grid pagination, sorting, and search request.
     * @param int|null       $filterId   Optional active filter ID.
     * @return array<string, mixed> List data array with rows and totals.
     */
    public function fetchList(
        UserInstance $instance,
        string $moduleName,
        GridRequest $request,
        ?int $filterId = null
    ): array;

    /**
     * Fetches a single record by ID from remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @param int            $id         Record ID.
     * @return array<string, mixed> Record data array.
     */
    public function fetchRecord(UserInstance $instance, string $moduleName, int $id): array;

    /**
     * Creates a new record on remote instance.
     *
     * @param UserInstance       $instance   Target user instance.
     * @param string               $moduleName Module machine name.
     * @param array<string, mixed> $payload    Record fields data.
     * @return array<string, mixed> Created record response array.
     */
    public function createRecord(UserInstance $instance, string $moduleName, array $payload): array;

    /**
     * Updates an existing record on remote instance.
     *
     * @param UserInstance       $instance   Target user instance.
     * @param string               $moduleName Module machine name.
     * @param int                  $id         Record ID.
     * @param array<string, mixed> $payload    Record fields data to update.
     * @return array<string, mixed> Updated record response array.
     */
    public function updateRecord(
        UserInstance $instance,
        string $moduleName,
        int $id,
        array $payload
    ): array;

    /**
     * Deletes a record on remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @param int            $id         Record ID.
     * @return array<string, mixed> Deletion result response array.
     */
    public function deleteRecord(UserInstance $instance, string $moduleName, int $id): array;

    /**
     * Fetches audit log timeline for a record from remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @param int            $id         Record ID.
     * @return array<string, mixed> Timeline data array.
     */
    public function fetchTimeline(UserInstance $instance, string $moduleName, int $id): array;

    /**
     * Resolves record navigation metadata (prev/next/position) within active filter from remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @param int            $id         Record primary key.
     * @param GridRequest    $request    Grid pagination and filter parameters.
     * @param int|null       $filterId   Optional active filter ID.
     * @return array<string, mixed> Navigation data array.
     */
    public function fetchNavigation(
        UserInstance $instance,
        string $moduleName,
        int $id,
        GridRequest $request,
        ?int $filterId = null
    ): array;

    /**
     * Updates record lifecycle status code on remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @param int            $id         Record primary key.
     * @param int            $status     Target status code (1=Available, 2=Archived, 3=Trash).
     * @return array<string, mixed> Status update result response array.
     */
    public function updateStatus(UserInstance $instance, string $moduleName, int $id, int $status): array;

    /**
     * Fetches active user options for assignment picklists from remote instance.
     *
     * @param UserInstance $instance Target user instance.
     * @return array<int, array{id: int, label: string, name: string}> List of active user users.
     */
    public function fetchRemoteUsers(UserInstance $instance): array;

    /**
     * Fetches inventory line items for a document record from remote instance.
     *
     * @param UserInstance $instance   Target user instance.
     * @param string         $moduleName Module machine name.
     * @param int            $recordId   Document record identifier.
     * @return array<string, mixed> Inventory items response array.
     */
    public function fetchInventoryItems(UserInstance $instance, string $moduleName, int $recordId): array;

    /**
     * Saves inventory line items for a document record on remote instance.
     *
     * @param UserInstance                   $instance   Target user instance.
     * @param string                           $moduleName Module machine name.
     * @param int                              $recordId   Document record identifier.
     * @param array<int, array<string, mixed>> $items      Line items array.
     * @return array<string, mixed> Save result response array.
     */
    public function saveInventoryItems(
        UserInstance $instance,
        string $moduleName,
        int $recordId,
        array $items
    ): array;

    /**
     * Recalculates inventory line items, taxes, discounts, and currency conversion on remote instance.
     *
     * @param UserInstance       $instance   Target user instance.
     * @param string               $moduleName Module machine name.
     * @param int                  $recordId   Document record identifier.
     * @param array<string, mixed> $payload    Calculation payload with raw items and currency.
     * @return array<string, mixed> Calculation result with updated items and summary.
     */
    public function calculateInventoryItems(
        UserInstance $instance,
        string $moduleName,
        int $recordId,
        array $payload
    ): array;
}

