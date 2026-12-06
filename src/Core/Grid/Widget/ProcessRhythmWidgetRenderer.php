<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Kanban\KanbanBatchSignalsLoader;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Application\Service\ProcessRhythmRowQueryService;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dashboard & Grid "Process Rhythm Assistant" widget renderer:
 * surfaces open records across any process-enabled module (`process_config_json IS NOT NULL`)
 * in the active tier that lack a planned follow-up task or have breached their stage `sla_max_hours`.
 *
 * @package App\Core\Grid\Widget
 */
final readonly class ProcessRhythmWidgetRenderer implements WidgetRendererInterface
{
    public const string WIDGET_NAME = 'process_rhythm_assistant';
    private const string SPAN_CLOSE = '</span>';

    private string $defaultPrefix;

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = $this->resolveActivePrefix($defaultPrefix, false);
    }

    /** {@inheritdoc} */
    public function supports(WidgetMetadata $widget): bool
    {
        return $widget->name === self::WIDGET_NAME || $widget->handlerClass === self::class;
    }

    /** {@inheritdoc} */
    public function render(
        RelationGridMetadata $relation,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): string {
        $limit = min(20, max(1, (int) ($relation->widgetParams['limit'] ?? 6)));
        $targetMod = isset($relation->widgetParams['target_module'])
            ? (string) $relation->widgetParams['target_module']
            : null;
        $basePath = $this->resolveBasePath($request);
        $alerts = $this->collectRhythmAlerts($context, $targetMod, $limit, $basePath);
        $title = $this->esc($relation->label !== '' ? $relation->label : 'Work Rhythm Assistant');

        return '<div class="card h-100 border-0 shadow-none d-flex flex-column" data-rhythm-assistant="1">'
            . '<div class="card-header py-2 px-3 bg-transparent border-bottom d-flex align-items-center '
            . 'justify-content-between">'
            . '<span class="fw-semibold d-inline-flex align-items-center gap-2">'
            . '<i class="bi bi-lightning-charge text-warning" aria-hidden="true"></i>'
            . $title . self::SPAN_CLOSE
            . '<span class="badge bg-warning-subtle text-warning">' . count($alerts) . self::SPAN_CLOSE
            . '</div>'
            . '<div class="card-body p-2 overflow-auto flex-grow-1">'
            . $this->renderAlertListHtml($alerts)
            . '</div></div>';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function collectRhythmAlerts(
        PermissionContext $context,
        ?string $onlyModule = null,
        int $limit = 6,
        string $basePath = '',
    ): array {
        if ($this->pdo === null || !$context->isAuthenticated() || $this->guard === null) {
            return [];
        }

        $prefix = $this->resolveActivePrefix($this->defaultPrefix);
        $modules = $this->loadProcessEnabledModules($prefix, $onlyModule);
        $procRepo = new SqlProcessMetadataRepository($this->pdo, $prefix);
        $signalsLoader = new KanbanBatchSignalsLoader($this->pdo, $prefix);
        $rowQueryService = new ProcessRhythmRowQueryService($this->pdo);
        $alerts = [];

        foreach ($modules as $modRow) {
            $modName = (string) ($modRow['name'] ?? '');
            if ($modName === '' || !$this->guard->canView($context, 'module', $modName)) {
                continue;
            }
            $batch = $this->inspectModuleRecords(
                $modRow,
                $prefix,
                $basePath,
                $context,
                $procRepo,
                $signalsLoader,
                $rowQueryService
            );
            array_push($alerts, ...$batch);
            if (count($alerts) >= $limit) {
                break;
            }
        }

        return array_slice($alerts, 0, $limit);
    }

    /**
     * @param array<string, mixed> $modRow
     * @return list<array<string, mixed>>
     */
    private function inspectModuleRecords(
        array $modRow,
        string $prefix,
        string $basePath,
        PermissionContext $context,
        SqlProcessMetadataRepository $procRepo,
        KanbanBatchSignalsLoader $signalsLoader,
        ProcessRhythmRowQueryService $rowQueryService,
    ): array {
        $modName = (string) ($modRow['name'] ?? '');
        $table = (string) ($modRow['table_name'] ?? '');
        $cfg = $procRepo->findModuleProcessConfig($modName, $prefix);
        $cols = $this->pdo !== null && str_starts_with($table, $prefix)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        $stageCol = $cfg?->stageField;
        if ($cfg === null || $stageCol === null || !isset($cols[$stageCol]) || $this->guard === null) {
            return [];
        }

        $titleCol = $this->resolveTitleColumn($cols);
        $tsCol = $this->resolveTimestampColumn($cols, $cfg->stageEnteredAtField);
        $selectCols = array_values(array_filter(
            [...RecordSecurityRowReader::SECURITY_COLUMNS, $stageCol, $titleCol, $tsCol],
            static fn(?string $c): bool => $c !== null
                && ($c === CoOwnerSnapshotColumn::COLUMN || isset($cols[$c]))
        ));
        $rawRows = $rowQueryService->queryScopedModuleRows(
            $modName,
            $table,
            $cols,
            $selectCols,
            $context,
            $this->guard
        );
        $guard = $this->guard;
        $rows = array_values(array_filter(
            $rawRows,
            static fn(array $r): bool => ((int) ($r['special_access'] ?? 1) === 1)
                && $guard->canRecord($context, $r + ['module_name' => $modName], 'read')
        ));
        if ($rows === []) {
            return [];
        }

        $ids = array_values(array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $rows));
        $planned = $signalsLoader->fetchRecordIdsWithPlannedFollowup($modName, $ids, $prefix);
        $stageMap = $procRepo->findStageOptions($modName, $stageCol, $prefix);
        $route = $this->prefixRoute((string) ($modRow['route_url'] ?? ('/' . $modName)), $basePath);

        return $this->filterAlertRows(
            $rows,
            ['module' => $modName, 'route' => $route, 'stage' => $stageCol, 'title' => $titleCol, 'ts' => $tsCol],
            $stageMap,
            $planned
        );
    }

    /**
     * @param list<array<string, mixed>>                                        $rows
     * @param array<string, string|null>                                        $metaCols
     * @param array<string, \App\Core\Process\Domain\Model\StageOptionMetadata> $stageMap
     * @param array<int, true>                                                  $planned
     * @return list<array<string, mixed>>
     */
    private function filterAlertRows(array $rows, array $metaCols, array $stageMap, array $planned): array
    {
        $modName = (string) $metaCols['module'];
        $route = (string) $metaCols['route'];
        $stageCol = (string) $metaCols['stage'];
        $titleCol = $metaCols['title'];
        $tsCol = $metaCols['ts'];
        $found = [];
        foreach ($rows as $r) {
            $id = (int) ($r['id'] ?? 0);
            $meta = $stageMap[(string) ($r[$stageCol] ?? '')] ?? null;
            if ($meta !== null && $meta->isTerminal()) {
                continue;
            }
            $noNext = !isset($planned[$id]);
            $slaBreached = $this->isSlaBreached($r, $tsCol, $meta?->slaMaxHours);
            if ($noNext || $slaBreached) {
                $found[] = [
                    'id'           => $id,
                    'module'       => $modName,
                    'title'        => ($titleCol !== null && !empty($r[$titleCol])) ? (string) $r[$titleCol] : "#{$id}",
                    'url'          => $route . '/' . $id,
                    'no_next_step' => $noNext,
                    'sla_breached' => $slaBreached,
                ];
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $cols
     */
    private function resolveTimestampColumn(array $cols, ?string $configuredField): ?string
    {
        if ($configuredField !== null && isset($cols[$configuredField])) {
            return $configuredField;
        }

        return isset($cols['updated_at']) ? 'updated_at' : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadProcessEnabledModules(string $prefix, ?string $onlyModule): array
    {
        $modTable = $prefix . 'core_module_records';
        $cols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable) : [];
        if (!isset($cols['process_config_json'])) {
            return [];
        }
        $extra = ($onlyModule !== null && $onlyModule !== '') ? ' AND `name` = :mod' : '';
        $sql = 'SELECT `name`, `table_name`, `route_url` FROM ' . SqlIdentifierValidator::quote($modTable)
             . ' WHERE `process_config_json` IS NOT NULL AND `process_config_json` != \'\'' . $extra . ' LIMIT 10';

        try {
            $stmt = $this->pdo?->prepare($sql);
            $stmt?->execute(($onlyModule !== null && $onlyModule !== '') ? [':mod' => $onlyModule] : []);

            return $stmt !== null ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[ProcessRhythmWidgetRenderer::loadProcessEnabledModules] ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isSlaBreached(array $row, ?string $tsCol, ?int $slaMaxHours): bool
    {
        if ($tsCol === null || $slaMaxHours === null || $slaMaxHours <= 0 || empty($row[$tsCol])) {
            return false;
        }
        $ts = strtotime((string) $row[$tsCol]);

        return $ts !== false && ((time() - $ts) / 3600.0) > $slaMaxHours;
    }

    /**
     * @param array<string, mixed> $cols
     */
    private function resolveTitleColumn(array $cols): ?string
    {
        foreach (['name', 'title', 'subject', 'order_number', 'quote_number'] as $cand) {
            if (isset($cols[$cand])) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $alerts
     */
    private function renderAlertListHtml(array $alerts): string
    {
        if ($alerts === []) {
            return '<div class="text-center text-secondary py-4 small">'
                . '<i class="bi bi-check2-all fs-3 d-block text-success mb-1"></i>'
                . 'All active process records have scheduled next steps and healthy SLA.</div>';
        }

        $rows = [];
        foreach ($alerts as $a) {
            $badge = $a['sla_breached']
                ? '<span class="badge bg-danger-subtle text-danger">SLA Breached' . self::SPAN_CLOSE
                : '<span class="badge bg-warning-subtle text-warning">No Next Step' . self::SPAN_CLOSE;
            $rows[] = '<a href="' . $this->esc((string) $a['url']) . '" '
                . 'class="list-group-item list-group-item-action py-2 px-2 d-flex align-items-center '
                . 'justify-content-between gap-2">'
                . '<span class="small fw-medium text-truncate">' . $this->esc((string) $a['title']) . self::SPAN_CLOSE
                . $badge . '</a>';
        }

        return '<div class="list-group list-group-flush">' . implode('', $rows) . '</div>';
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = trim((string) $request->getAttribute('base_path', ''));
        if ($attr !== '' && $attr !== '/') {
            return '/' . trim($attr, '/');
        }
        $uriPath = $request->getUri()->getPath();
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        if ($tierAlt !== '' && preg_match('#^/(' . $tierAlt . ')(?=/|$)#', $uriPath, $m) === 1) {
            return '/' . $m[1];
        }

        return '';
    }

    private function prefixRoute(string $rawRoute, string $basePath): string
    {
        $cleanRoute = '/' . ltrim(rtrim(trim($rawRoute), '/'), '/');
        $cleanBase = $basePath !== '' && $basePath !== '/' ? ('/' . trim($basePath, '/')) : '';
        if ($cleanBase === '' || $cleanRoute === $cleanBase || str_starts_with($cleanRoute, $cleanBase . '/')) {
            return $cleanRoute;
        }

        return $cleanBase . $cleanRoute;
    }

    private function resolveActivePrefix(?string $tablePrefix, bool $useDefault = true): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';
        if (TierRegistry::isValidPrefix((string) ($candidate))) {
            return $candidate;
        }
        if ($useDefault && TierRegistry::isValidPrefix((string) ($this->defaultPrefix))) {
            return $this->defaultPrefix;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }

    private function esc(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
