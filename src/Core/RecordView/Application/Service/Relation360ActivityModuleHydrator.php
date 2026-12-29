<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PolymorphicRelationManager;
use App\Core\Engine\Application\Service\RecordEmailAccessPolicy;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Hydrates `emails` (with shared-mailbox `RecordEmailAccessPolicy`) and `comments` (direct notes,
 * hierarchy FK rollups, and reverse `#record` mentions from other modules) as 1:1 full-module
 * relation blocks for the 360° right column.
 */
final readonly class Relation360ActivityModuleHydrator
{
    public const array COMMENT_ROLLUP_FK_MAP = [
        'companies' => 'company_id', 'partners' => 'partner_id', 'contacts' => 'contact_id',
        'projects' => 'project_id', 'contracts' => 'contract_id', 'tickets' => 'ticket_id',
        'project_stages' => 'stage_id', 'project_tasks' => 'task_id', 'opportunities' => 'opportunity_id',
    ];

    public const array EMAIL_ENTITY_FK_MAP = [
        'companies' => 'company_id', 'partners' => 'partner_id', 'contacts' => 'contact_id',
        'tickets' => 'ticket_id', 'projects' => 'project_id', 'contracts' => 'contract_id',
        'project_tasks' => 'task_id',
    ];

    public function __construct(
        private Relation360RowProjector $projector = new Relation360RowProjector(),
        private Relation360CatalogLoader $catalog = new Relation360CatalogLoader(),
    ) {
    }

    public function supportsEmailsForModule(PDO $pdo, string $prefix, string $moduleName, int $moduleId): bool
    {
        if ($moduleName === '' || $moduleName === 'emails') {
            return false;
        }
        $has1m = isset(self::EMAIL_ENTITY_FK_MAP[$moduleName]) || array_any(
            $this->catalog->load1mDefinitions($pdo, $prefix, $moduleId),
            static fn(array $def): bool => (string) ($def['target_name'] ?? '') === 'emails'
        );

        return $has1m || (new PolymorphicRelationManager($prefix))
            ->discoverPolymorphicSourcesTargeting($pdo, $moduleName, ['emails'], $prefix) !== [];
    }

    /**
     * @param array{module_name: string, module_id: int, record_id: int} $parentScope
     * @return array<string, mixed>|null
     */
    public function hydrateEmailsRelation(
        PDO $pdo,
        string $prefix,
        array $parentScope,
        PermissionContext $context,
        PermissionGuard $guard,
    ): ?array {
        $parentMod = $parentScope['module_name'];
        $allowed = $this->supportsEmailsForModule($pdo, $prefix, $parentMod, $parentScope['module_id'])
            && $guard->canView($context, 'module', 'emails');
        $modRow = $allowed ? $this->catalog->findActiveModuleRow($pdo, $prefix, 'emails') : null;
        $table = $modRow !== null ? $this->catalog->resolvePhysicalTable($pdo, $prefix, 'emails', $modRow) : null;
        $cols = $table !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table)) : [];
        $params = [];
        $matchSql = ($table !== null && $cols !== [])
            ? $this->buildEmailsMatchClause($pdo, $prefix, $table, $cols, $parentScope, $params)
            : '';
        if ($modRow === null || $table === null || $matchSql === '') {
            return null;
        }

        $scopedCtx = ($context->ownerScopeEnabled || $context->isSuperuser) ? $context : new PermissionContext(
            $context->actorUserId, $context->actorIp, false, true, $context->requestId, $context->actorStructureIds,
            $context->actorProfileId, $context->realUserId, $context->realUserName, $context->actorTierId,
            $context->actorCompanyId, $context->actorAccessId, $context->actorStructureId,
            $context->actorParentId, $context->actorEmail
        );
        $qLim = max(10, min(2000, (int) ($parentScope['query_limit'] ?? 100)));
        $scopeSql = (new RecordEmailAccessPolicy($pdo, $prefix, $guard))->appendEmailScope($table, $scopedCtx, $params);
        $saSql = in_array('special_access', $cols, true) ? ' AND `special_access` = 1' : '';
        $orderCol = in_array('received_at', $cols, true) ? 'received_at' : 'id';
        $sel = $this->projector->buildSafeSelectColumns($cols, '', $pdo, $table);
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($table)
            . " WHERE ({$matchSql}){$saSql}{$scopeSql} ORDER BY `{$orderCol}` DESC, `id` DESC LIMIT {$qLim}";

        $canSend = $guard->canView($context, 'module', 'webmail') || $guard->canAction($context, 'create', 'emails');
        $fkKey = self::EMAIL_ENTITY_FK_MAP[$parentMod] ?? 'related_party_ref';

        return $this->packageEmailRows(
            $modRow + ['_max_items' => $qLim],
            $fkKey, $this->catalog->safeFetch($pdo, $sql, $params), $canSend, $context, $guard
        );
    }

    /**
     * @param array{module_name: string, module_id: int, record_id: int, module_type: string} $parentScope
     * @return array<string, mixed>|null
     */
    public function hydrateCommentsRelation(
        PDO $pdo,
        string $prefix,
        array $parentScope,
        PermissionContext $context,
        PermissionGuard $guard,
        Relation360RecordQueryHelper $helper,
    ): ?array {
        $parentMod = $parentScope['module_name'];
        $isEligible = $parentMod !== '' && $parentMod !== 'comments' && $parentScope['module_type'] !== 'log'
            && $guard->canView($context, 'module', 'comments');
        $cmmModRow = $isEligible ? $this->catalog->findActiveModuleRow($pdo, $prefix, 'comments') : null;
        $table = $cmmModRow !== null
            ? $this->catalog->resolvePhysicalTable($pdo, $prefix, 'comments', $cmmModRow)
            : null;
        $cols = $table !== null ? array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table)) : [];
        $hdFragment = ($table !== null && $cols !== [])
            ? $helper->buildHelpdeskCompanyFragment($prefix, 'comments', $cols, $context, $guard)
            : null;
        if ($cmmModRow === null || $table === null || $hdFragment === null) {
            return null;
        }

        $params = $hdFragment[1];
        $matchSql = $this->buildCommentsMatchClause($pdo, $prefix, $table, $cols, $parentScope, $params);
        if ($matchSql === '') {
            return null;
        }

        $qLim = max(10, min(2000, (int) ($parentScope['query_limit'] ?? 100)));
        $saSql = in_array('special_access', $cols, true) ? ' AND `special_access` = 1' : '';
        $sel = $this->buildCommentsSelectList($pdo, $table, $cols);
        $sql = "SELECT {$sel} FROM " . SqlIdentifierValidator::quote($table)
            . " WHERE ({$matchSql}){$saSql}{$hdFragment[0]} ORDER BY `id` DESC LIMIT {$qLim}";

        return $this->packageCommentRows(
            ['pdo' => $pdo, 'prefix' => $prefix, 'mod_row' => $cmmModRow, 'helper' => $helper, 'limit' => $qLim],
            $parentScope, $this->catalog->safeFetch($pdo, $sql, $params), $context, $guard
        );
    }

    /**
     * @param list<string>                                               $cols
     * @param array{module_name: string, module_id: int, record_id: int} $parentScope
     * @param array<string, mixed>                                       $params
     */
    private function buildEmailsMatchClause(
        PDO $pdo, string $prefix, string $table, array $cols, array $parentScope, array &$params,
    ): string {
        $clauses = [];
        $parentMod = $parentScope['module_name'];
        $recordId = $parentScope['record_id'];
        $fk = self::EMAIL_ENTITY_FK_MAP[$parentMod] ?? '';
        if ($fk !== '' && in_array($fk, $cols, true)) {
            $clauses[] = SqlIdentifierValidator::quote($fk) . ' = :em_fk_pid';
            $params[':em_fk_pid'] = $recordId;
        }
        $ref = $parentMod . ':' . $recordId;
        foreach (['related_party_ref', 'contact_ref', 'process_ref', 'subprocess_ref'] as $idx => $slot) {
            if (in_array($slot, $cols, true)) {
                $clauses[] = SqlIdentifierValidator::quote($slot) . " = :em_ref_{$idx}";
                $params[":em_ref_{$idx}"] = $ref;
            }
        }
        $relTable = $table . '_relations';
        if ($parentScope['module_id'] > 0 && SqlTableSchemaHelper::tableExists($pdo, $relTable)) {
            $qRel = SqlIdentifierValidator::quote($relTable);
            $qTbl = SqlIdentifierValidator::quote($table);
            $clauses[] = "EXISTS (SELECT 1 FROM {$qRel} rel WHERE rel.`record_id` = {$qTbl}.`id` "
                . 'AND rel.`target_module_id` = :em_rel_mod AND rel.`target_record_id` = :em_rel_rid)';
            $params[':em_rel_mod'] = $parentScope['module_id'];
            $params[':em_rel_rid'] = $recordId;
        }
        $oppPivot = $prefix . 'rel_opportunities_emails_records';
        if ($parentMod === 'opportunities' && SqlTableSchemaHelper::tableExists($pdo, $oppPivot)) {
            $qPiv = SqlIdentifierValidator::quote($oppPivot);
            $qTbl = SqlIdentifierValidator::quote($table);
            $clauses[] = "EXISTS (SELECT 1 FROM {$qPiv} op WHERE op.`email_id` = {$qTbl}.`id` "
                . 'AND op.`opportunity_id` = :em_opp_id)';
            $params[':em_opp_id'] = $recordId;
        }

        return implode(' OR ', $clauses);
    }

    /**
     * @param list<string>                                                                     $cols
     * @param array{module_name: string, module_id: int, record_id: int, module_type: string} $parentScope
     * @param array<string, mixed>                                                             $params
     */
    private function buildCommentsMatchClause(
        PDO $pdo, string $prefix, string $table, array $cols, array $parentScope, array &$params,
    ): string {
        $clauses = [];
        $parentMod = $parentScope['module_name'];
        $recordId = $parentScope['record_id'];
        if (in_array('target_module', $cols, true) && in_array('target_record_id', $cols, true)) {
            $clauses[] = '(`target_module` = :cm_pmod AND `target_record_id` = :cm_prid)';
            $params[':cm_pmod'] = $parentMod;
            $params[':cm_prid'] = $recordId;
        }
        $fk = self::COMMENT_ROLLUP_FK_MAP[$parentMod] ?? '';
        if ($fk !== '' && in_array($fk, $cols, true)) {
            $clauses[] = SqlIdentifierValidator::quote($fk) . ' = :cm_fk_pid';
            $params[':cm_fk_pid'] = $recordId;
        }
        $menTbl = $prefix . 'mod_comments_records_mentions';
        if (SqlIdentifierValidator::isValid($menTbl) && SqlTableSchemaHelper::tableExists($pdo, $menTbl)) {
            $qMen = SqlIdentifierValidator::quote($menTbl);
            $qTbl = SqlIdentifierValidator::quote($table);
            $clauses[] = "EXISTS (SELECT 1 FROM {$qMen} m WHERE m.`comment_id` = {$qTbl}.`id` "
                . 'AND m.`target_module` = :cm_men_mod AND m.`target_record_id` = :cm_men_rid)';
            $params[':cm_men_mod'] = $parentMod;
            $params[':cm_men_rid'] = $recordId;
        }

        return implode(' OR ', $clauses);
    }

    /** @param list<string> $cols */
    private function buildCommentsSelectList(PDO $pdo, string $table, array $cols): string
    {
        $base = $this->projector->buildSafeSelectColumns($cols, '', $pdo, $table);
        if (!in_array('content', $cols, true)) {
            return $base;
        }
        $isSqlite = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $expr = $isSqlite ? 'SUBSTR(`content`, 1, 180)' : 'LEFT(`content`, 180)';

        return $base . ', ' . $expr . ' AS `comment_excerpt`';
    }

    /**
     * @param array<string, mixed>       $modRow
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function packageEmailRows(
        array $modRow, string $fkKey, array $rows, bool $canSend, PermissionContext $ctx, PermissionGuard $guard,
    ): array {
        $route = (string) ($modRow['route_url'] ?? '/emails');
        $canEditMod = $guard->canAction($ctx, 'edit', 'emails');
        $items = [];
        foreach ($rows as $row) {
            $readable = $this->projector->filterReadableColumns($row, 'emails', $ctx, $guard);
            $id = (int) ($row['id'] ?? 0);
            $itemUrl = rtrim($route, '/') . '/' . $id;
            $canEdit = $canEditMod && (int) ($row['is_locked'] ?? 0) !== 1
                && $guard->canRecord($ctx, $row + ['module_name' => 'emails'], 'edit');
            $scalars = [];
            foreach ($readable as $k => $v) {
                if (is_scalar($v) || $v === null) {
                    $scalars[(string) $k] = $v === null ? '' : trim((string) $v);
                }
            }
            $items[] = [
                'id' => $id, 'target_module' => 'emails', 'title' => $this->projector->extractDisplayTitle($readable),
                'status' => trim((string) ($readable['email_status'] ?? $readable['direction'] ?? '')),
                'amount' => null, 'currency' => '', 'hours' => null,
                'date' => trim((string) ($readable['received_at'] ?? $readable['created_at'] ?? '')),
                'email' => (string) ($readable['from_email'] ?? ''), 'phone' => '', 'job_title' => '',
                'fields' => $scalars, 'url' => $itemUrl, 'can_edit' => $canEdit,
                'edit_url' => $canEdit ? ($itemUrl . '/edit') : '',
            ];
        }

        $maxEmailItems = max(5, (int) ($modRow['_max_items'] ?? 100));

        return [
            'name' => 'emails', 'label' => (string) ($modRow['label'] ?? 'Emails'), 'target_module' => 'emails',
            'route_url' => $route, 'icon_class' => (string) ($modRow['icon_class'] ?? 'bi bi-envelope-at'),
            'relation_type' => '1:M', 'target_field_key' => $fkKey, 'can_create' => $canSend,
            'total_count' => count($items), 'total_amount' => null, 'total_hours' => null,
            'items' => array_slice($items, 0, 5), 'all_items' => array_slice($items, 0, $maxEmailItems),
        ];
    }

    /**
     * @param array{
     *     pdo: PDO, prefix: string, mod_row: array<string, mixed>,
     *     helper: Relation360RecordQueryHelper, limit?: int
     * } $env
     * @param array{module_name: string, module_id: int, record_id: int, module_type: string} $parentScope
     * @param list<array<string, mixed>>                                                       $rawRows
     * @return array<string, mixed>
     */
    private function packageCommentRows(
        array $env, array $parentScope, array $rawRows, PermissionContext $ctx, PermissionGuard $guard,
    ): array {
        $cmmModRow = $env['mod_row'];
        $route = (string) ($cmmModRow['route_url'] ?? '/comments');
        $canReadContent = $guard->canField($ctx, 'comments', 'content', 'read');
        $originCache = [];
        $items = [];

        foreach ($rawRows as $row) {
            if (!$guard->canRecord($ctx, $row + ['module_name' => 'comments'], 'read')) {
                continue;
            }
            $origMod = strtolower(trim((string) ($row['target_module'] ?? '')));
            $origId = (int) ($row['target_record_id'] ?? 0);
            $isExternal = $origMod !== ''
                && ($origMod !== $parentScope['module_name'] || $origId !== $parentScope['record_id']);
            if ($isExternal && !$this->isExternalOriginReadable($env, $origMod, $origId, $ctx, $guard, $originCache)) {
                continue;
            }
            $items[] = $this->formatCommentItem(
                $env['pdo'], $env['prefix'], $row, $route, $canReadContent, $isExternal
            );
        }

        $maxCommentItems = max(5, (int) ($env['limit'] ?? 100));

        return [
            'name' => 'comments', 'label' => (string) ($cmmModRow['label'] ?? 'Comments'),
            'target_module' => 'comments', 'route_url' => $route,
            'icon_class' => (string) ($cmmModRow['icon_class'] ?? 'bi bi-chat-dots'),
            'relation_type' => '1:M',
            'target_field_key' => self::COMMENT_ROLLUP_FK_MAP[$parentScope['module_name']] ?? 'target_record_id',
            'can_create' => $guard->canAction($ctx, 'create', 'comments'),
            'total_count' => count($items), 'total_amount' => null, 'total_hours' => null,
            'items' => array_slice($items, 0, 5), 'all_items' => array_slice($items, 0, $maxCommentItems),
        ];
    }

    /**
     * @param array{pdo: PDO, prefix: string, mod_row: array<string, mixed>, helper: Relation360RecordQueryHelper} $env
     * @param array<string, bool> $cache
     */
    private function isExternalOriginReadable(
        array $env, string $origMod, int $origId, PermissionContext $ctx, PermissionGuard $guard, array &$cache,
    ): bool {
        $key = $origMod . ':' . $origId;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        if ($origId <= 0 || !$guard->canView($ctx, 'module', $origMod)) {
            $cache[$key] = false;
            return false;
        }
        $modRow = $this->catalog->findActiveModuleRow($env['pdo'], $env['prefix'], $origMod);
        $table = $modRow !== null
            ? $this->catalog->resolvePhysicalTable($env['pdo'], $env['prefix'], $origMod, $modRow) : null;
        $origRow = $table !== null ? (new RecordSecurityRowReader())->fetch($env['pdo'], $table, $origId) : null;
        $cache[$key] = $origRow !== null
            && ((int) ($origRow['special_access'] ?? 1) === 1)
            && $env['helper']->passesHelpdeskCompanyRow($env['prefix'], $origMod, $origRow, $ctx, $guard)
            && $guard->canRecord($ctx, $origRow + ['module_name' => $origMod], 'read');

        return $cache[$key];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function formatCommentItem(
        PDO $pdo, string $prefix, array $row, string $commentsRoute, bool $canReadContent, bool $isExternal,
    ): array {
        $id = (int) ($row['id'] ?? 0);
        $rawSnippet = $canReadContent ? trim(strip_tags((string) ($row['comment_excerpt'] ?? ''))) : '';
        $cleanSnippet = (string) preg_replace('/\s+/u', ' ', $rawSnippet);
        if (mb_strlen($cleanSnippet) > 90) {
            $cleanSnippet = mb_substr($cleanSnippet, 0, 87) . '...';
        }
        $title = $cleanSnippet !== '' ? $cleanSnippet : ('#' . $id);
        $origMod = strtolower(trim((string) ($row['target_module'] ?? '')));
        $origId = (int) ($row['target_record_id'] ?? 0);
        $origModRow = $isExternal ? $this->catalog->findActiveModuleRow($pdo, $prefix, $origMod) : null;
        $origRoute = (string) ($origModRow['route_url'] ?? ('/' . str_replace('_', '-', $origMod)));
        $url = ($isExternal && $origId > 0)
            ? (rtrim($origRoute, '/') . '/' . $origId)
            : (rtrim($commentsRoute, '/') . '/' . $id);
        $statusBadge = ((int) ($row['is_pinned'] ?? 0) === 1) ? 'Pinned' : '';
        if ($isExternal) {
            $statusBadge = '#' . ((string) ($origModRow['label'] ?? $origMod));
        }
        $createdAt = trim((string) ($row['created_at'] ?? ''));

        return [
            'id' => $id, 'target_module' => 'comments', 'title' => $title, 'status' => $statusBadge,
            'amount' => null, 'currency' => '', 'hours' => null, 'date' => $createdAt,
            'email' => '', 'phone' => '', 'job_title' => '',
            'fields' => [
                'id' => (string) $id, 'content' => $cleanSnippet,
                'target_module' => $origMod, 'target_record_id' => (string) $origId, 'created_at' => $createdAt,
            ],
            'url' => $url, 'can_edit' => false, 'edit_url' => '',
        ];
    }
}
