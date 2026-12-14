<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Recent record audit activity feed widget (`RecordHistoryWidgetRenderer`).
 *
 * Displays recent record creations and updates from tier audit tables
 * with strict module read ACL checks and tier-aware record links.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class RecordHistoryWidgetRenderer implements DeclarativeWidgetInterface
{
    public const string WIDGET_NAME = 'record_history';
    private const int DEFAULT_LIMIT = 10;
    private const int MAX_LIMIT = 30;

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix = AppTier::PREFIX_PANEL,
        private ?PermissionGuard $guard = null,
    ) {
    }

    /** {@inheritdoc} */
    public static function getWidgetDefinition(): array
    {
        return [
            'name'             => self::WIDGET_NAME,
            'label'            => 'Recent Record History',
            'category'         => 'list',
            'handler_class'    => self::class,
            'default_w'        => 6,
            'default_h'        => 5,
            'min_w'            => 3,
            'max_w'            => 12,
            'min_h'            => 3,
            'max_h'            => 12,
            'is_resizable'     => 1,
            'is_movable'       => 1,
            'is_active'        => 1,
            'is_system'        => 1,
            'description'      => 'Timeline of recent record creations and modifications in the active workspace',
            'target_placement' => 'dashboard',
            'default_params'   => ['type' => 'record_history', 'limit' => self::DEFAULT_LIMIT],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return in_array($widget->name, [self::WIDGET_NAME, 'recent_updates', 'history_timeline'], true)
            || str_ends_with($widget->name, '_history')
            || $widget->handlerClass === self::class;
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($relation->widgetParams['limit'] ?? self::DEFAULT_LIMIT)));
        $entries = $context->isAuthenticated()
            ? $this->fetchHistoryEntries($relation->widgetParams, $context, $limit)
            : [];
        $rawTitle = $relation->label !== '' ? $relation->label : 'Recent Updates';
        $title = htmlspecialchars($rawTitle, ENT_QUOTES, 'UTF-8');
        $basePath = $this->resolveBasePath($request);

        if ($entries === []) {
            return sprintf(
                '<div class="card h-100 shadow-sm widget-history-card" id="widget-tile-%d" data-widget-type="list">'
                . '<div class="card-header py-2 px-3 d-flex align-items-center justify-content-between">'
                . '<h4 class="card-title m-0 fs-5 fw-semibold">%s</h4><span class="badge">0</span></div>'
                . '<div class="card-body text-secondary py-4 text-center">No recent activity recorded.</div></div>',
                $relation->id,
                $title,
            );
        }

        $itemsHtml = '';
        foreach ($entries as $entry) {
            $itemsHtml .= $this->renderEntryItem($entry, $basePath);
        }

        return sprintf(
            '<div class="card h-100 shadow-sm widget-history-card" id="widget-tile-%d" data-widget-type="list">'
            . '<div class="card-header py-2 px-3 d-flex align-items-center justify-content-between">'
            . '<h4 class="card-title m-0 fs-5 fw-semibold">%s</h4><span class="badge">%d</span></div>'
            . '<ul class="list-group list-group-flush">%s</ul></div>',
            $relation->id,
            $title,
            count($entries),
            $itemsHtml,
        );
    }

    /** @param array<string, mixed> $entry */
    private function renderEntryItem(array $entry, string $basePath): string
    {
        $mod = (string) ($entry['module_name'] ?? '');
        $recId = (int) ($entry['record_id'] ?? 0);
        $op = strtoupper((string) ($entry['operation'] ?? 'UPDATE'));
        $ts = htmlspecialchars((string) ($entry['created_at'] ?? ''), ENT_QUOTES, 'UTF-8');
        $modSlug = str_replace('_', '-', $mod);
        $href = ($modSlug !== '' && $recId > 0)
            ? htmlspecialchars($basePath . '/' . $modSlug . '/' . $recId, ENT_QUOTES, 'UTF-8')
            : '';
        $text = ($mod !== '' ? $mod : 'record') . ($recId > 0 ? ' #' . $recId : '');
        $label = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $link = $href !== '' ? '<a href="' . $href . '" class="fw-semibold">' . $label . '</a>' : $label;

        return sprintf(
            '<li class="list-group-item py-2 px-3 d-flex justify-content-between align-items-center">'
            . '<div><span class="badge bg-secondary-subtle text-secondary-emphasis me-2">%s</span>%s</div>'
            . '<span class="text-secondary fs-7">%s</span></li>',
            htmlspecialchars($op, ENT_QUOTES, 'UTF-8'),
            $link,
            $ts,
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function fetchHistoryEntries(array $params, PermissionContext $context, int $limit): array
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($this->tablePrefix, 'table_prefix');
        $candidates = [
            ['table' => $this->resolveAuditTableName($safePrefix, 'update'), 'op' => 'update'],
            ['table' => $this->resolveAuditTableName($safePrefix, 'create'), 'op' => 'create'],
        ];
        $scopeSelf = !$context->isSuperuser || (($params['user_scope'] ?? '') === 'current_user');
        $merged = [];
        foreach ($candidates as $cand) {
            $rows = $this->queryAuditTable($cand['table'], $cand['op'], $context, $scopeSelf, $limit);
            $merged = [...$merged, ...$rows];
        }

        usort(
            $merged,
            static fn(array $a, array $b): int => strcmp(
                (string) ($b['created_at'] ?? ''),
                (string) ($a['created_at'] ?? '')
            )
        );

        return array_slice($merged, 0, $limit);
    }

    private function resolveAuditTableName(string $safePrefix, string $op): string
    {
        $primary = $safePrefix . 'logs_audit_' . $op . '_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $primary) !== []) {
            return $primary;
        }

        return $safePrefix . 'mod_logs_audit_' . $op . '_records';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryAuditTable(
        string $table,
        string $op,
        PermissionContext $context,
        bool $scopeSelf,
        int $limit,
    ): array {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $modCol = $this->firstPresentColumn($cols, ['module_name', 'module']);
        $recCol = $this->firstPresentColumn($cols, ['record_id', 'entity_id']);
        if ($cols === [] || $modCol === null || $recCol === null) {
            return [];
        }

        $userCol = $this->firstPresentColumn($cols, ['actor_id', 'user_id', 'owner']);
        $tsCol = isset($cols['created_at']) ? 'created_at' : 'id';
        $useUserFilter = $scopeSelf && $userCol !== null;
        $where = $useUserFilter ? ' WHERE ' . SqlIdentifierValidator::quote($userCol) . ' = :uid' : '';
        $sql = sprintf(
            'SELECT %s AS `module_name`, %s AS `record_id`, %s AS `created_at` FROM %s%s ORDER BY %s DESC LIMIT %d',
            SqlIdentifierValidator::quote($modCol),
            SqlIdentifierValidator::quote($recCol),
            SqlIdentifierValidator::quote($tsCol),
            SqlIdentifierValidator::quote($table),
            $where,
            SqlIdentifierValidator::quote($tsCol),
            $limit,
        );

        return $this->executeAuditSelect($sql, $useUserFilter ? $context->actorUserId : null, $op, $context);
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $candidates
     */
    private function firstPresentColumn(array $cols, array $candidates): ?string
    {
        foreach ($candidates as $col) {
            if (isset($cols[$col])) {
                return $col;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function executeAuditSelect(
        string $sql,
        ?int $userId,
        string $op,
        PermissionContext $context,
    ): array {
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($userId !== null) {
                $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
            }
            $stmt->execute();
            $filtered = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $modName = (string) ($row['module_name'] ?? '');
                if ($this->guard === null || $modName === '' || $this->guard->canView($context, 'module', $modName)) {
                    $row['operation'] = $op;
                    $filtered[] = $row;
                }
            }

            return $filtered;
        } catch (Exception $e) {
            error_log('[RecordHistoryWidgetRenderer] Audit query failed: ' . $e->getMessage());
            return [];
        }
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('base_path');
        if (is_string($attr) && $attr !== '') {
            return rtrim($attr, '/');
        }
        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        $prefix = ($tier !== null && !$tier->isControlPlane()) ? ('/' . $tier->folderName()) : '';
        $reqPath = $request->getUri()->getPath();

        return ($prefix !== '' && ($reqPath === $prefix || str_starts_with($reqPath, $prefix . '/'))) ? $prefix : '';
    }
}
