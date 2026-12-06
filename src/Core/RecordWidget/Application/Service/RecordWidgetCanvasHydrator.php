<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Domain\Model\RecordModuleLayoutConfig;
use App\Core\RecordWidget\Domain\Model\RecordWidgetMetadata;
use App\Core\RecordWidget\RecordWidgetRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Hydrates structured view models for non-structural Record Widgets assigned to a module
 * or specific `view_slug` in `*_core_relation_record_widget_records` through `RecordWidgetRegistry`
 * while threading authenticated `PermissionContext` and DI-injected `PermissionGuard`.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordWidgetCanvasHydrator
{
    private const array STRUCTURAL_WIDGETS = [
        'record_fields_summary',
        'widget-fields-summary',
        'record_relations',
        'record_relation_table',
        'widget-relations',
        'record_checklist',
        'widget-checklist',
        'record_translations',
        'widget-translations',
    ];

    private string $tablePrefix;
    private RecordWidgetRegistry $registry;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?RecordWidgetRegistry $registry = null,
        private ?PermissionGuard $guard = null,
    ) {
        $resolved = $tablePrefix !== null && TierRegistry::isValidPrefix((string) (trim($tablePrefix)))
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        $this->tablePrefix = TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
        $this->registry = $registry ?? RecordWidgetRegistry::createDefault(
            $this->pdo,
            $this->tablePrefix,
            $this->guard
        );
    }

    /**
     * Hydrates custom GridStack canvas tiles strictly for an authenticated actor authorized on the parent record.
     * Fails closed (returns `[]`) when `$context` is null/unauthenticated or `$this->guard` is omitted.
     *
     * @param array<string, mixed> $record
     * @return list<array<string, mixed>>
     */
    public function hydrateTiles(
        string $moduleName,
        int $recordId,
        array $record,
        string $activeViewSlug,
        RecordModuleLayoutConfig $layoutConfig,
        ?int $actorUserId = null,
        ?PermissionContext $context = null,
    ): array {
        $recordWithId = array_merge(['id' => $recordId], $record);
        if (
            $this->pdo === null
            || $moduleName === ''
            || $recordId <= 0
            || $context === null
            || !$context->isAuthenticated()
            || $this->guard === null
            || !$this->guard->canRecord($context, $recordWithId + ['module_name' => $moduleName], 'read')
        ) {
            return [];
        }

        $effectiveActorId = $context->actorUserId > 0 ? $context->actorUserId : $actorUserId;
        $rows = $this->fetchAssignedCustomWidgetRows($moduleName, $activeViewSlug, $effectiveActorId);
        if ($rows === []) {
            return [];
        }

        $configSvc = new RecordWidgetModuleConfigService($this->pdo, $this->tablePrefix);
        $tiles = [];

        foreach ($rows as $row) {
            $name = (string) ($row['widget_name'] ?? '');
            if ($name === '' || in_array($name, self::STRUCTURAL_WIDGETS, true)) {
                continue;
            }
            $tiles[] = $this->buildHydratedTile(
                $row,
                $name,
                $configSvc,
                $layoutConfig,
                $recordWithId,
                $moduleName,
                $context
            );
        }

        return $tiles;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $recordWithId
     * @return array<string, mixed>
     */
    private function buildHydratedTile(
        array $row,
        string $name,
        RecordWidgetModuleConfigService $configSvc,
        RecordModuleLayoutConfig $layoutConfig,
        array $recordWithId,
        string $moduleName,
        PermissionContext $context,
    ): array {
        $domId = $configSvc->normalizeWidgetId($name);
        $params = $this->mergeWidgetParams($row['default_params'] ?? null, $row['widget_params'] ?? null);
        $coords = $layoutConfig->getWidgetLayout($domId);
        $type = (string) ($row['widget_type'] ?? 'custom');
        $label = (string) ($row['rel_label'] ?? $row['widget_label'] ?? $name);
        $widgetMeta = RecordWidgetMetadata::fromRow([
            'id'             => (int) ($row['widget_id'] ?? 0),
            'name'           => $name,
            'label'          => $label,
            'category'       => (string) ($row['category'] ?? 'overview'),
            'widget_type'    => $type,
            'handler_class'  => (string) ($row['handler_class'] ?? ''),
            'default_params' => $params,
        ]);
        $hydrated = $this->registry->hydrateTile(
            $widgetMeta,
            $recordWithId,
            $moduleName,
            $this->tablePrefix,
            $context,
            $this->guard
        );

        return array_merge($hydrated, [
            'dom_id'        => $domId,
            'widget_name'   => $name,
            'widget_type'   => $type,
            'label'         => $label,
            'x'             => $coords['x'] ?? (int) ($row['pos_x'] ?? 0),
            'y'             => $coords['y'] ?? (int) ($row['pos_y'] ?? 12),
            'w'             => $coords['w'] ?? (int) ($row['width'] ?? 6),
            'h'             => $coords['h'] ?? (int) ($row['height'] ?? 6),
            'is_hidden'     => $layoutConfig->isWidgetHidden($domId),
            'target_module' => (string) ($hydrated['target_module'] ?? $params['target_module'] ?? $moduleName),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAssignedCustomWidgetRows(
        string $moduleName,
        string $activeViewSlug,
        ?int $actorUserId,
    ): array {
        $prefix = $this->tablePrefix;
        $modTable = $prefix . 'core_module_records';
        $relTable = $prefix . 'core_relation_record_widget_records';
        $wTable = $prefix . 'core_record_widget_records';
        $relCols = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable) : [];
        if ($relCols === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $wTable) === []) {
            return [];
        }

        $viewClause = isset($relCols['view_slug'])
            ? ' AND (r.`view_slug` IS NULL OR r.`view_slug` = \'\' OR r.`view_slug` = :vslug)'
            : '';
        $sql = 'SELECT r.`widget_id`, r.`label` AS `rel_label`, r.`pos_x`, r.`pos_y`, r.`width`, r.`height`, '
             . 'r.`widget_params`, w.`name` AS `widget_name`, w.`label` AS `widget_label`, '
             . 'w.`widget_type`, w.`default_params` '
             . 'FROM ' . SqlIdentifierValidator::quote($relTable) . ' r '
             . 'INNER JOIN ' . SqlIdentifierValidator::quote($wTable) . ' w ON w.`id` = r.`widget_id` '
             . 'INNER JOIN ' . SqlIdentifierValidator::quote($modTable) . ' m ON m.`id` = r.`module_id` '
             . 'WHERE m.`name` = :mod AND r.`is_active` = 1 AND w.`is_active` = 1 '
             . 'AND (r.`user_id` = :uid OR r.`user_id` IS NULL)' . $viewClause
             . ' ORDER BY r.`sort_order` ASC, r.`id` ASC';

        $params = [':mod' => strtolower(trim($moduleName)), ':uid' => $actorUserId];
        if ($viewClause !== '') {
            $params[':vslug'] = $activeViewSlug;
        }

        $rows = [];
        try {
            $stmt = $this->pdo !== null ? $this->pdo->prepare($sql) : false;
            if ($stmt !== false) {
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (PDOException $e) {
            error_log('[RecordWidgetCanvasHydrator::fetchAssignedCustomWidgetRows] ' . $e->getMessage());
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function mergeWidgetParams(mixed $rawDefault, mixed $rawOverride): array
    {
        $def = is_string($rawDefault) && $rawDefault !== '' ? json_decode($rawDefault, true) : $rawDefault;
        $ovr = is_string($rawOverride) && $rawOverride !== '' ? json_decode($rawOverride, true) : $rawOverride;

        return array_merge(is_array($def) ? $def : [], is_array($ovr) ? $ovr : []);
    }
}
