<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Read-only persistence contract for template enrichment queries (line items, counterparties,
 * and primary organizational structure issuer details).
 *
 * @package App\Core\Template\Domain\Repository
 */
interface TemplateEnrichmentReadRepositoryInterface
{
    /**
     * Resolves the companion `*_line_items` table name for a `*_records` base table when present in the schema.
     */
    public function resolveLineItemsTable(string $baseTable): ?string;

    /**
     * Fetches raw line-item rows ordered by `sort_order` and `id` for a parent record ID.
     *
     * @param list<string> $columns
     * @return list<array<string, mixed>>
     */
    public function fetchLineItemsForRecord(string $lineItemsTable, array $columns, int $recordId): array;

    /**
     * Fetches a counterparty row (including security columns on real DB drivers) by primary key.
     *
     * @param list<string> $baseColumns
     * @return array<string, mixed>|null
     */
    public function fetchCounterpartyRow(string $rawTable, array $baseColumns, int $recordId): ?array;

    /**
     * Fetches the primary active organizational structure row for template issuer context.
     *
     * @param list<string> $candidateColumns
     * @return array<string, mixed>|null
     */
    public function fetchPrimaryStructureIssuerRow(string $tablePrefix, array $candidateColumns): ?array;
}
