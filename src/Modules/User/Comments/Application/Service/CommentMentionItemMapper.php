<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Comments\Application\DTO\CommentMentionItemDto;
use Exception;
use PDO;

/**
 * Maps database comment mention rows into structured DTOs with resolved relational context titles.
 */
final readonly class CommentMentionItemMapper
{
    public function __construct(
        private PDO $pdo,
        private CommentMentionParserService $parserService,
        private string $tablePrefix = 'c_',
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Resolves display titles for referenced companies, projects, and tickets with CBAC and special_access checks.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, string>
     */
    public function resolveBatchTitles(array $rows, ?PermissionContext $context = null): array
    {
        if (($context !== null || $this->permissionGuard !== null)
            && ($context === null || $this->permissionGuard === null || !$context->isAuthenticated())
        ) {
            return [];
        }

        $ids = $this->extractEntityIds($rows);
        $titles = [];

        $entities = [
            ['tickets', 'subject', 'tickets_', 'Ticket #'],
            ['companies', 'name', 'companies_', 'Company #'],
            ['projects', 'project_name', 'projects_', 'Project #'],
        ];

        foreach ($entities as [$module, $col, $prefix, $defaultLabel]) {
            if (!empty($ids[$module]) && $this->canViewEntityModule($context, $module)) {
                $titles = array_merge($titles, $this->fetchEntityTitles(
                    $module,
                    $this->tablePrefix . "mod_{$module}_records",
                    $col,
                    $ids[$module],
                    $prefix,
                    $defaultLabel,
                    $context
                ));
            }
        }

        return $titles;
    }

    private function canViewEntityModule(?PermissionContext $context, string $module): bool
    {
        if ($context === null) {
            return $this->permissionGuard === null;
        }
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, 'detail', $module);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<int, int>>
     */
    private function extractEntityIds(array $rows): array
    {
        $ticketIds = [];
        $companyIds = [];
        $projectIds = [];

        foreach ($rows as $r) {
            if (!empty($r['ticket_id'])) {
                $ticketIds[] = (int) $r['ticket_id'];
            }
            if (!empty($r['company_id'])) {
                $companyIds[] = (int) $r['company_id'];
            }
            if (!empty($r['project_id'])) {
                $projectIds[] = (int) $r['project_id'];
            }
        }

        return [
            'tickets'   => array_values(array_unique($ticketIds)),
            'companies' => array_values(array_unique($companyIds)),
            'projects'  => array_values(array_unique($projectIds)),
        ];
    }

    /**
     * @param array<int, int> $ids
     * @return array<string, string>
     */
    private function fetchEntityTitles(
        string $module,
        string $table,
        string $titleCol,
        array $ids,
        string $prefix,
        string $defaultLabel,
        ?PermissionContext $context = null
    ): array {
        if ($ids === []) {
            return [];
        }

        $titles = [];
        try {
            $params = [];
            $placeholders = [];
            foreach (array_values($ids) as $idx => $entityId) {
                $key = ':id_' . $idx;
                $placeholders[] = $key;
                $params[$key] = (int) $entityId;
            }
            $accessSql = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
                ? ' AND `special_access` = 1'
                : '';
            $cols = ["`id`", "`{$titleCol}`"];
            foreach (['owner', 'co_owners', 'special_access'] as $col) {
                if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, $col)) {
                    $cols[] = "`{$col}`";
                }
            }
            $sql = 'SELECT ' . implode(', ', $cols)
                . " FROM `{$table}` WHERE `id` IN (" . implode(',', $placeholders) . "){$accessSql}";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($context !== null && !$this->canReadEntityRow($context, $module, $row)) {
                    continue;
                }
                $rowId = (int) $row['id'];
                $titles[$prefix . $rowId] = (string) ($row[$titleCol] ?? ($defaultLabel . $rowId));
            }
        } catch (Exception $e) {
            error_log('[CommentMentionItemMapper] Title lookup failed: ' . $e->getMessage());
        }

        return $titles;
    }

    /** @param array<string, mixed> $row */
    private function canReadEntityRow(?PermissionContext $context, string $module, array $row): bool
    {
        if ($context === null || $this->permissionGuard === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->permissionGuard->canRecord($context, $row + ['module_name' => $module], 'read');
    }

    /**
     * Maps a database row to CommentMentionItemDto.
     *
     * @param array<string, mixed>  $row
     * @param array<string, mixed>  $userTokens
     * @param int                   $watermarkTs
     * @param int                   $userId
     * @param array<string, string> $titles
     */
    public function mapRowToDto(
        array $row,
        array $userTokens,
        int $watermarkTs,
        int $userId,
        array $titles
    ): CommentMentionItemDto {
        $id = (int) $row['id'];
        $content = (string) ($row['content'] ?? '');
        $created = (string) ($row['created_at'] ?? '');
        $ownerId = (int) ($row['owner'] ?? 0);
        $createdTs = strtotime($created);

        $isRead = ($createdTs <= $watermarkTs) || ($ownerId === $userId);

        $authorName = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        if ($authorName === '') {
            $authorName = (string) ($row['username'] ?? 'User');
        }

        [$matchType, $matchLabel] = $this->determineMatchedMention($content, $userTokens);

        $targetMod = (string) ($row['target_module'] ?? 'records');
        $targetId = (int) ($row['target_record_id'] ?? 0);
        $targetTitle = $titles[$targetMod . '_' . $targetId] ?? ('Record #' . $targetId);

        $cid = !empty($row['company_id']) ? (int) $row['company_id'] : null;
        $pid = !empty($row['project_id']) ? (int) $row['project_id'] : null;
        $tid = !empty($row['ticket_id']) ? (int) $row['ticket_id'] : null;

        return new CommentMentionItemDto(
            id: $id,
            content: $content,
            formattedContent: $this->parserService->parseToHtml($content),
            createdAt: $created,
            createdAtRelative: $this->formatRelativeTime($created),
            authorId: $ownerId,
            authorName: $authorName,
            authorAvatar: !empty($row['avatar_url']) ? (string) $row['avatar_url'] : null,
            isRead: $isRead,
            targetModule: $targetMod,
            targetRecordId: $targetId,
            targetRecordTitle: $targetTitle,
            companyId: $cid,
            companyTitle: $cid ? ($titles['companies_' . $cid] ?? ('Company #' . $cid)) : null,
            projectId: $pid,
            projectTitle: $pid ? ($titles['projects_' . $pid] ?? ('Project #' . $pid)) : null,
            ticketId: $tid,
            ticketTitle: $tid ? ($titles['tickets_' . $tid] ?? ('Ticket #' . $tid)) : null,
            matchedMentionType: $matchType,
            matchedMentionLabel: $matchLabel
        );
    }

    /**
     * Determines whether mention was direct user mention or structure node mention.
     *
     * @param string               $content    Raw comment text.
     * @param array<string, mixed> $userTokens Resolved user tokens.
     * @return array{0: string, 1: string}
     */
    public function determineMatchedMention(string $content, array $userTokens): array
    {
        $lower = mb_strtolower($content);
        $directTokens = is_array($userTokens['direct'] ?? null) ? $userTokens['direct'] : [];
        $structureTokens = is_array($userTokens['structure'] ?? null) ? $userTokens['structure'] : [];

        foreach ($directTokens as $dt) {
            if (str_contains($lower, '@' . mb_strtolower((string) $dt))) {
                return ['direct_user', '@' . $dt];
            }
        }

        foreach ($structureTokens as $st) {
            if (str_contains($lower, '@' . mb_strtolower((string) $st))) {
                return ['structure_node', 'Department: ' . str_replace('_', ' ', (string) $st)];
            }
        }

        return ['direct_user', '@mention'];
    }

    /**
     * Formats timestamp into friendly human relative string.
     *
     * @param string $datetime Raw ISO or SQL datetime.
     * @return string Human-friendly relative label.
     */
    public function formatRelativeTime(string $datetime): string
    {
        $ts = strtotime($datetime);
        $diff = time() - $ts;

        if ($diff < 3600) {
            return $diff < 60 ? 'just now' : ((int) floor($diff / 60)) . ' min ago';
        }

        return $this->formatDayOrDate($ts);
    }

    /**
     * Formats day or date for older timestamps.
     *
     * @param int $ts Timestamp.
     * @return string Formatted date string.
     */
    private function formatDayOrDate(int $ts): string
    {
        $commentDate = date('Y-m-d', $ts);
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        if ($commentDate === $today) {
            return 'today ' . date('H:i', $ts);
        }
        if ($commentDate === $yesterday) {
            return 'yesterday ' . date('H:i', $ts);
        }

        return date('Y-m-d H:i', $ts);
    }
}
