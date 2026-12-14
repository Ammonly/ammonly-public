<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\RecordTab;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\ModuleMetadata;

/**
 * Computes `O(1)` in-memory badge counts for single-record 360 tabs from pre-fetched record
 * aggregates (linked emails, hierarchy counts, relation summaries) without N+1 database queries.
 */
final readonly class RecordTabBadgeCounterService
{
    /**
     * @param array<string, mixed>      $record
     * @param list<array<string,mixed>> $linkedEmails
     * @param array<string, mixed>      $hierarchy
     * @param array<string, int>        $explicitCounts
     * @return array<string, int>
     */
    public function buildBadgeCounts(
        ModuleMetadata $module,
        array $record,
        array $linkedEmails = [],
        array $hierarchy = [],
        array $explicitCounts = [],
    ): array {
        $counts = [];
        foreach ($explicitCounts as $key => $val) {
            if (is_string($key) && $key !== '') {
                $counts[$key] = max(0, (int) $val);
            }
        }

        if ($module->supportsEmailThread() && !isset($counts['ticket_emails'])) {
            $counts['ticket_emails'] = count($linkedEmails);
            $counts['emails'] = count($linkedEmails);
        }

        if (isset($hierarchy['related_count']) && is_numeric($hierarchy['related_count'])) {
            $counts['hierarchy'] ??= max(0, (int) $hierarchy['related_count']);
        }

        if (isset($record['items_count']) && is_numeric($record['items_count'])) {
            $counts['inventory_items'] ??= max(0, (int) $record['items_count']);
        }
        if (isset($record['comments_count']) && is_numeric($record['comments_count'])) {
            $counts['related_comments'] ??= max(0, (int) $record['comments_count']);
        }

        return $counts;
    }
}
