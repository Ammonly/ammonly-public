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
 * Compact agenda / mini-calendar dashboard widget (`CalendarMiniWidgetRenderer`).
 *
 * Supports both unified (`start_date`/`title`) and split (`date_start`+`time_start`/`subject`)
 * calendar table schemas with owner scoping and tier-prefixed links.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class CalendarMiniWidgetRenderer implements DeclarativeWidgetInterface
{
    public const string WIDGET_NAME = 'calendar_mini';
    private const int DEFAULT_LIMIT = 8;
    private const int MAX_LIMIT = 25;
    private const string SQL_DATE_START = '`date_start`';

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
            'label'            => 'Mini Calendar Agenda',
            'category'         => 'list',
            'handler_class'    => self::class,
            'default_w'        => 4,
            'default_h'        => 5,
            'min_w'            => 3,
            'max_w'            => 12,
            'min_h'            => 3,
            'max_h'            => 12,
            'is_resizable'     => 1,
            'is_movable'       => 1,
            'is_active'        => 1,
            'is_system'        => 1,
            'description'      => 'Compact agenda view of upcoming calendar events and tasks',
            'source_module'    => 'calendar',
            'target_placement' => 'dashboard',
            'default_params'   => ['type' => 'calendar_mini', 'limit' => self::DEFAULT_LIMIT],
        ];
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return in_array($widget->name, [self::WIDGET_NAME, 'upcoming_calendar_mini'], true)
            || $widget->handlerClass === self::class;
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($relation->widgetParams['limit'] ?? self::DEFAULT_LIMIT)));
        $events = $this->canReadCalendar($context)
            ? $this->fetchUpcomingEvents($relation->widgetParams, $context, $limit)
            : [];
        $rawTitle = $relation->label !== '' ? $relation->label : 'Calendar Agenda';
        $title = htmlspecialchars($rawTitle, ENT_QUOTES, 'UTF-8');
        $basePath = $this->resolveBasePath($request);

        if ($events === []) {
            return sprintf(
                '<div class="card h-100 shadow-sm widget-calendar-mini-card" '
                . 'id="widget-tile-%d" data-widget-type="list">'
                . '<div class="card-header py-2 px-3 d-flex align-items-center justify-content-between">'
                . '<h4 class="card-title m-0 fs-5 fw-semibold">%s</h4><span class="badge">0</span></div>'
                . '<div class="card-body text-secondary py-4 text-center">No upcoming calendar events.</div></div>',
                $relation->id,
                $title,
            );
        }

        $rowsHtml = '';
        foreach ($events as $ev) {
            $id = (int) ($ev['id'] ?? 0);
            $evTitle = htmlspecialchars((string) ($ev['event_title'] ?? ('#' . $id)), ENT_QUOTES, 'UTF-8');
            $evStart = htmlspecialchars((string) ($ev['event_start'] ?? ''), ENT_QUOTES, 'UTF-8');
            $href = htmlspecialchars($basePath . '/calendar/' . $id, ENT_QUOTES, 'UTF-8');
            $rowsHtml .= sprintf(
                '<li class="list-group-item py-2 px-3 d-flex justify-content-between align-items-center">'
                . '<a href="%s" class="fw-semibold text-truncate me-2">%s</a>'
                . '<span class="badge bg-primary-subtle text-primary-emphasis">%s</span></li>',
                $href,
                $evTitle,
                $evStart,
            );
        }

        return sprintf(
            '<div class="card h-100 shadow-sm widget-calendar-mini-card" '
            . 'id="widget-tile-%d" data-widget-type="list">'
            . '<div class="card-header py-2 px-3 d-flex align-items-center justify-content-between">'
            . '<h4 class="card-title m-0 fs-5 fw-semibold">%s</h4><span class="badge">%d</span></div>'
            . '<ul class="list-group list-group-flush">%s</ul></div>',
            $relation->id,
            $title,
            count($events),
            $rowsHtml,
        );
    }

    private function canReadCalendar(PermissionContext $context): bool
    {
        if (!$context->isAuthenticated()) {
            return false;
        }

        return $this->guard === null || $this->guard->canView($context, 'module', 'calendar');
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function fetchUpcomingEvents(array $params, PermissionContext $context, int $limit): array
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($this->tablePrefix, 'table_prefix');
        $table = $safePrefix . 'mod_calendar_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $titleCol = $this->resolveTitleColumn($cols);
        [$dateCol, $startSelect] = $this->resolveStartExpressions($cols);
        if ($cols === [] || $titleCol === null || $dateCol === null) {
            return [];
        }

        [$whereSql, $bind] = $this->buildCalendarWhere($cols, $dateCol, $params, $context);
        $sql = sprintf(
            'SELECT `id`, %s AS `event_title`, %s AS `event_start` FROM %s WHERE %s ORDER BY %s ASC LIMIT %d',
            SqlIdentifierValidator::quote($titleCol),
            $startSelect,
            SqlIdentifierValidator::quote($table),
            $whereSql,
            $dateCol,
            $limit,
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bind);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[CalendarMiniWidgetRenderer] Query failed: ' . $e->getMessage());
            return [];
        }
    }

    /** @param array<string, mixed> $cols */
    private function resolveTitleColumn(array $cols): ?string
    {
        foreach (['title', 'subject', 'name'] as $cand) {
            if (isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{0: string|null, 1: string}
     */
    private function resolveStartExpressions(array $cols): array
    {
        if (isset($cols['start_date'])) {
            return ['`start_date`', '`start_date`'];
        }
        if (!isset($cols['date_start'])) {
            return [null, ''];
        }
        $selectExpr = self::SQL_DATE_START;
        if (isset($cols['time_start'])) {
            $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
            $selectExpr = $isSqlite
                ? "TRIM(COALESCE(`date_start`, '') || ' ' || COALESCE(`time_start`, ''))"
                : "TRIM(CONCAT(COALESCE(`date_start`, ''), ' ', COALESCE(`time_start`, '')))";
        }

        return [self::SQL_DATE_START, $selectExpr];
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $params
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function buildCalendarWhere(
        array $cols,
        string $dateCol,
        array $params,
        PermissionContext $context,
    ): array {
        $whereParts = ["{$dateCol} >= :from_date"];
        $bind = [':from_date' => date('Y-m-d')];
        if (isset($cols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }
        $scopeOwner = !$context->isSuperuser || (($params['user_scope'] ?? '') === 'current_user');
        if ($scopeOwner && isset($cols['owner'])) {
            $whereParts[] = '`owner` = :uid';
            $bind[':uid'] = $context->actorUserId;
        }

        return [implode(' AND ', $whereParts), $bind];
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
