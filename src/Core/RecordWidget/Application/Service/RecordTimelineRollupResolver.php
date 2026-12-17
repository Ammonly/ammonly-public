<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Aggregates a unified 360° chronological stream for a parent record together with
 * BOLA-authorized child relation records (`rollup_relations`), tagging each rolled-up
 * activity with its origin record badge and URL.
 */
final readonly class RecordTimelineRollupResolver
{
    private const array CHILD_SOURCES = ['comments', 'calendar', 'emails', 'documents'];
    private const int MAX_CHILD_RECORDS = 4;

    /**
     * @param list<array<string, mixed>> $hydratedRelations Authorized relation descriptors.
     * @param list<string>               $rollupModules     Module names eligible for child timeline roll-up.
     * @return array{
     *     entries: list<array<string, mixed>>,
     *     counts: array{all: int, comment: int, calendar: int, email: int, document: int, checklist: int, audit: int},
     *     unread_count: int,
     *     last_read_at: ?string
     * }
     */
    public function resolveUnifiedTimeline(
        RecordTimelineAggregatorService $aggregator,
        string $prefix,
        string $moduleName,
        int $recordId,
        PermissionContext $context,
        array $hydratedRelations = [],
        array $rollupModules = [],
    ): array {
        $emptyCounts = [
            'all'       => 0,
            'comment'   => 0,
            'calendar'  => 0,
            'email'     => 0,
            'document'  => 0,
            'checklist' => 0,
            'audit'     => 0,
        ];
        if ($moduleName === '' || $recordId <= 0 || !$context->isAuthenticated()) {
            return ['entries' => [], 'counts' => $emptyCounts, 'unread_count' => 0, 'last_read_at' => null];
        }

        $seenIds = [];
        $merged = $this->loadDirectParentEntries($aggregator, $prefix, $moduleName, $recordId, $context, $seenIds);
        $childTargets = $this->collectAuthorizedChildTargets($hydratedRelations, $rollupModules);
        foreach ($childTargets as $child) {
            $this->appendChildEntries($aggregator, $prefix, $child, $context, $seenIds, $merged);
        }

        usort($merged, static function (array $a, array $b): int {
            $pinCmp = ((int) ($b['is_pinned'] ?? false)) <=> ((int) ($a['is_pinned'] ?? false));
            $dateCmp = strcmp((string) ($b['occurred_at'] ?? ''), (string) ($a['occurred_at'] ?? ''));

            return $pinCmp !== 0 ? $pinCmp : $dateCmp;
        });

        $sliced = $aggregator->hydrateEntryAuthors($prefix, array_slice($merged, 0, 35), $context);
        $actorId = $context->getAuditActorUserId() > 0 ? $context->getAuditActorUserId() : $context->actorUserId;
        $readSvc = new RecordTimelineReadStateService($aggregator->getPdo(), $prefix);
        $lastReadAt = $readSvc->getLastReadAt($moduleName, $recordId, $actorId, $prefix);
        $annotated = $readSvc->annotateEntries($sliced, $lastReadAt, $actorId);

        return [
            'entries'      => $annotated['entries'],
            'counts'       => $this->computeEntryTypeCounts($annotated['entries'], $emptyCounts),
            'unread_count' => $annotated['unread_count'],
            'last_read_at' => $annotated['last_read_at'],
        ];
    }

    /**
     * @param array<string, bool> $seenIds
     * @return list<array<string, mixed>>
     */
    private function loadDirectParentEntries(
        RecordTimelineAggregatorService $aggregator,
        string $prefix,
        string $moduleName,
        int $recordId,
        PermissionContext $context,
        array &$seenIds,
    ): array {
        $direct = $aggregator->aggregateStream($moduleName, $recordId, null, null, 35, $prefix, $context);
        $out = [];
        foreach ($direct as $entry) {
            $eid = (string) ($entry['id'] ?? '');
            if ($eid !== '') {
                $seenIds[$eid] = true;
            }
            $entry['is_rollup'] = false;
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * @param array{module: string, module_label: string, id: int, title: string, url: string} $child
     * @param array<string, bool>                                                              $seenIds
     * @param list<array<string, mixed>>                                                       $merged
     */
    private function appendChildEntries(
        RecordTimelineAggregatorService $aggregator,
        string $prefix,
        array $child,
        PermissionContext $context,
        array &$seenIds,
        array &$merged,
    ): void {
        $entries = $aggregator->aggregateAuthorizedChildStream(
            $child['module'],
            $child['id'],
            self::CHILD_SOURCES,
            8,
            $prefix,
            $context
        );
        foreach ($entries as $ce) {
            $eid = (string) ($ce['id'] ?? '');
            if ($eid !== '' && isset($seenIds[$eid])) {
                continue;
            }
            if ($eid !== '') {
                $seenIds[$eid] = true;
            }
            $ce['is_rollup'] = true;
            $ce['origin_module'] = $child['module'];
            $ce['origin_module_label'] = $child['module_label'];
            $ce['origin_record_id'] = $child['id'];
            $ce['origin_title'] = $child['title'];
            $ce['origin_url'] = $child['url'];
            $merged[] = $ce;
        }
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array{
     *     all: int, comment: int, calendar: int, email: int, document: int, checklist: int, audit: int
     * } $counts
     * @return array{
     *     all: int, comment: int, calendar: int, email: int, document: int, checklist: int, audit: int
     * }
     */
    private function computeEntryTypeCounts(array $entries, array $counts): array
    {
        $counts['all'] = count($entries);
        foreach ($entries as $item) {
            $type = (string) ($item['type'] ?? '');
            if (array_key_exists($type, $counts)) {
                $counts[$type]++;
            }
        }

        return $counts;
    }

    /**
     * @param list<array<string, mixed>> $hydratedRelations
     * @param list<string>               $rollupModules
     * @return list<array{module: string, module_label: string, id: int, title: string, url: string}>
     */
    private function collectAuthorizedChildTargets(array $hydratedRelations, array $rollupModules): array
    {
        $targets = [];
        $seen = [];
        foreach ($hydratedRelations as $rel) {
            $targetMod = (string) ($rel['target_module'] ?? '');
            $isAllowed = $targetMod !== '' && ($rollupModules === [] || in_array($targetMod, $rollupModules, true));
            if (!$isAllowed) {
                continue;
            }
            $this->collectTargetsFromRelation($rel, $targetMod, $seen, $targets);
            if (count($targets) >= self::MAX_CHILD_RECORDS) {
                break;
            }
        }

        return array_slice($targets, 0, self::MAX_CHILD_RECORDS);
    }

    /**
     * @param array<string, mixed>                                                                 $rel
     * @param array<string, bool>                                                                  $seen
     * @param list<array{module: string, module_label: string, id: int, title: string, url: string}> $targets
     */
    private function collectTargetsFromRelation(array $rel, string $targetMod, array &$seen, array &$targets): void
    {
        $modLabel = (string) ($rel['label'] ?? ucfirst($targetMod));
        $items = is_array($rel['items'] ?? null) ? $rel['items'] : [];
        foreach ($items as $item) {
            $cid = (int) ($item['id'] ?? 0);
            $key = $targetMod . ':' . $cid;
            if ($cid <= 0 || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $targets[] = [
                'module'       => $targetMod,
                'module_label' => $modLabel,
                'id'           => $cid,
                'title'        => (string) ($item['title'] ?? ('#' . $cid)),
                'url'          => (string) ($item['url'] ?? ''),
            ];
        }
    }
}
