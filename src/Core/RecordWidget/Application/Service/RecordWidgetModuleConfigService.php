<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Domain\Model\RecordModuleLayoutConfig;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Service resolving module-level record widget visibility, layout coordinates, and toolbar flags
 * strictly within the active tier (`p_`, `h_`, `c_`, `s_`) with zero cross-tier table probing.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordWidgetModuleConfigService
{
    private const array VALID_PREFIXES = ['p_', 'h_', 'c_', 's_'];
    private const string WIDGET_SUMMARY = 'widget-fields-summary';
    private const string WIDGET_RELATIONS = 'widget-relations';
    private const string REC_FIELDS_SUMMARY = 'record_fields_summary';
    private const string REC_RELATIONS = 'record_relations';
    private const string REC_RELATION_TABLE = 'record_relation_table';

    /**
     * @var array<string, array{
     *     hidden_widgets: list<string>,
     *     layout: array<string, array{x: int, y: int, w: int, h: int}>,
     *     hide_tab_headers: bool
     * }>
     */
    public const array MODULE_DEFAULTS = [
        'system_languages' => [
            'hidden_widgets'   => [
                self::WIDGET_SUMMARY,
                self::REC_FIELDS_SUMMARY,
                self::WIDGET_RELATIONS,
                self::REC_RELATIONS,
                self::REC_RELATION_TABLE,
            ],
            'layout'           => [
                'widget-translations' => ['x' => 0, 'y' => 0, 'w' => 12, 'h' => 12],
                self::WIDGET_RELATIONS => ['x' => 0, 'y' => 12, 'w' => 12, 'h' => 12],
                self::WIDGET_SUMMARY  => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 12],
            ],
            'hide_tab_headers' => true,
        ],
        'automation_cron'  => [
            'hidden_widgets'   => [self::WIDGET_RELATIONS, self::REC_RELATIONS, self::REC_RELATION_TABLE],
            'layout'           => [
                self::WIDGET_SUMMARY   => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 12],
                'widget-cron-activity' => ['x' => 4, 'y' => 0, 'w' => 8, 'h' => 12],
                self::WIDGET_RELATIONS => ['x' => 4, 'y' => 12, 'w' => 8, 'h' => 12],
            ],
            'hide_tab_headers' => false,
        ],
        'cron'             => [
            'hidden_widgets'   => [self::WIDGET_RELATIONS, self::REC_RELATIONS, self::REC_RELATION_TABLE],
            'layout'           => [
                self::WIDGET_SUMMARY   => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 12],
                'widget-cron-activity' => ['x' => 4, 'y' => 0, 'w' => 8, 'h' => 12],
                self::WIDGET_RELATIONS => ['x' => 4, 'y' => 12, 'w' => 8, 'h' => 12],
            ],
            'hide_tab_headers' => false,
        ],
    ];

    /** @var array<string, string> Map of catalog machine names to client DOM widget IDs. */
    private const array WIDGET_ID_ALIASES = [
        self::REC_FIELDS_SUMMARY => self::WIDGET_SUMMARY,
        self::REC_RELATIONS      => self::WIDGET_RELATIONS,
        self::REC_RELATION_TABLE => self::WIDGET_RELATIONS,
        'record_translations'    => 'widget-translations',
        'record_cron_activity'   => 'widget-cron-activity',
        'record_timeline'        => 'widget-timeline',
        'record_kpi_metrics'     => 'widget-kpi-metrics',
        'record_quick_actions'   => 'widget-quick-actions',
        'record_checklist'       => 'widget-checklist',
    ];

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $this->resolveValidatedPrefix($tablePrefix);
    }

    /**
     * Resolves the effective record widget layout configuration for a given module.
     */
    public function resolveModuleConfig(
        string $moduleName,
        ?int $moduleId = null,
        ?int $userId = null,
    ): RecordModuleLayoutConfig {
        $canonicalModule = strtolower(trim($moduleName));
        $baseDefaults = self::MODULE_DEFAULTS[$canonicalModule] ?? [
            'hidden_widgets'   => [],
            'layout'           => [
                self::WIDGET_SUMMARY   => ['x' => 0, 'y' => 0, 'w' => 4, 'h' => 12],
                self::WIDGET_RELATIONS => ['x' => 4, 'y' => 0, 'w' => 8, 'h' => 12],
            ],
            'hide_tab_headers' => false,
        ];

        $hiddenWidgets = $baseDefaults['hidden_widgets'];
        $layout = $baseDefaults['layout'];
        $hideTabHeaders = $baseDefaults['hide_tab_headers'];

        if ($this->pdo !== null && $moduleId !== null && $moduleId > 0) {
            $this->applyDatabaseConfigOverrides($moduleId, $userId, $hiddenWidgets, $layout, $hideTabHeaders);
        }

        if ($this->pdo !== null && $userId !== null && $userId > 0) {
            $userPrefLayout = $this->fetchUserPreferenceLayout($canonicalModule, $userId);
            if ($userPrefLayout !== []) {
                $layout = array_merge($layout, $userPrefLayout);
            }
        }

        $this->adjustRelationsWidgetLayout($layout, $hiddenWidgets);

        return new RecordModuleLayoutConfig(
            moduleName: $canonicalModule,
            hiddenWidgets: $hiddenWidgets,
            layout: $layout,
            hideTabHeaders: $hideTabHeaders,
        );
    }

    /**
     * Normalizes a catalog machine name into a frontend GridStack DOM ID.
     */
    public function normalizeWidgetId(string $widgetName): string
    {
        return self::WIDGET_ID_ALIASES[$widgetName] ?? $widgetName;
    }

    /**
     * @param list<string>                      $hiddenWidgets
     * @param array<string, array<string, int>> $layout
     */
    private function applyDatabaseConfigOverrides(
        int $moduleId,
        ?int $userId,
        array &$hiddenWidgets,
        array &$layout,
        bool &$hideTabHeaders,
    ): void {
        $dbConfig = $this->fetchFromDatabase($moduleId, $userId);
        if ($dbConfig['hidden_widgets'] !== []) {
            $hiddenWidgets = array_values(array_unique(array_merge($hiddenWidgets, $dbConfig['hidden_widgets'])));
        }
        if ($dbConfig['active_widgets'] !== []) {
            $hiddenWidgets = array_values(array_diff($hiddenWidgets, $dbConfig['active_widgets']));
        }
        if ($dbConfig['layout'] !== []) {
            $layout = array_merge($layout, $dbConfig['layout']);
        }
        if (isset($dbConfig['hide_tab_headers'])) {
            $hideTabHeaders = (bool) $dbConfig['hide_tab_headers'];
        }
    }

    /**
     * @param array<string, array<string, int>> $layout
     * @param list<string>                      $hiddenWidgets
     */
    private function adjustRelationsWidgetLayout(array &$layout, array $hiddenWidgets): void
    {
        $isSummaryHidden = in_array(self::WIDGET_SUMMARY, $hiddenWidgets, true)
            || in_array(self::REC_FIELDS_SUMMARY, $hiddenWidgets, true);

        if (!$isSummaryHidden && isset($layout[self::WIDGET_RELATIONS])) {
            if ($layout[self::WIDGET_RELATIONS]['w'] > 8 || $layout[self::WIDGET_RELATIONS]['x'] === 0) {
                $layout[self::WIDGET_RELATIONS]['x'] = 4;
                $layout[self::WIDGET_RELATIONS]['w'] = 8;
            }
            if (!isset($layout['widget-cron-activity'])) {
                $layout[self::WIDGET_RELATIONS]['y'] = 0;
            }
        }
    }

    /**
     * Fetches user-customized widget layout positions strictly from the active tier's preference table.
     *
     * @return array<string, array{x: int, y: int, w: int, h: int}>
     */
    private function fetchUserPreferenceLayout(string $moduleName, int $userId): array
    {
        $prefTable = $this->resolveActiveTierTable('core_user_preference_records');
        if ($prefTable === null || $this->pdo === null) {
            return [];
        }

        $layout = [];
        try {
            $sql = 'SELECT `preference_value` FROM ' . SqlIdentifierValidator::quote($prefTable)
                 . ' WHERE `user_id` = :user_id AND `preference_key` = :key '
                 . 'AND (`module_name` = :mod OR `module_name` IS NULL) '
                 . 'ORDER BY (`module_name` IS NOT NULL) DESC, `id` DESC LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':user_id' => $userId, ':key' => 'record_widgets_layout', ':mod' => $moduleName]);
            $raw = $stmt->fetchColumn();
            /** @var mixed $decoded */
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $layout = $this->extractCoordinatesFromDecoded($decoded);
            }
        } catch (PDOException $e) {
            error_log('[RecordWidgetModuleConfigService::fetchUserPreferenceLayout] ' . $e->getMessage());
        }

        return $layout;
    }

    /**
     * @param array<mixed> $decoded
     * @return array<string, array{x: int, y: int, w: int, h: int}>
     */
    private function extractCoordinatesFromDecoded(array $decoded): array
    {
        $layout = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $domId = $this->normalizeWidgetId($id);
            $layout[$domId] = [
                'x' => max(0, (int) ($item['x'] ?? 0)),
                'y' => max(0, (int) ($item['y'] ?? 0)),
                'w' => max(1, min(12, (int) ($item['w'] ?? 6))),
                'h' => max(2, min(24, (int) ($item['h'] ?? 12))),
            ];
        }

        return $layout;
    }

    /**
     * Fetches relation placements strictly from the active tier's widget catalog and relation tables.
     *
     * @return array{
     *     hidden_widgets: list<string>,
     *     active_widgets: list<string>,
     *     layout: array<string, array{x: int, y: int, w: int, h: int}>,
     *     hide_tab_headers?: bool
     * }
     */
    private function fetchFromDatabase(int $moduleId, ?int $userId): array
    {
        $result = [
            'hidden_widgets' => [],
            'active_widgets' => [],
            'layout'         => [],
        ];
        $relTable = $this->resolveActiveTierTable('core_relation_record_widget_records');
        $wTable = $this->resolveActiveTierTable('core_record_widget_records');
        if ($relTable === null || $wTable === null || $this->pdo === null) {
            return $result;
        }

        try {
            $sql = 'SELECT r.`name` AS `rel_name`, r.`pos_x`, r.`pos_y`, r.`width`, r.`height`, '
                 . 'r.`is_active`, r.`widget_params`, w.`name` AS `widget_name` '
                 . 'FROM ' . SqlIdentifierValidator::quote($relTable) . ' r '
                 . 'LEFT JOIN ' . SqlIdentifierValidator::quote($wTable) . ' w ON w.`id` = r.`widget_id` '
                 . 'WHERE r.`module_id` = :module_id AND (r.`user_id` = :user_id OR r.`user_id` IS NULL) '
                 . 'ORDER BY r.`user_id` ASC, r.`sort_order` ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                'module_id' => $moduleId,
                'user_id'   => $userId,
            ]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $result = $this->applyWidgetRowConfig($result, $row);
            }
        } catch (PDOException $e) {
            error_log('[RecordWidgetModuleConfigService::fetchFromDatabase] ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @param array{
     *     hidden_widgets: list<string>,
     *     active_widgets: list<string>,
     *     layout: array<string, array{x: int, y: int, w: int, h: int}>,
     *     hide_tab_headers?: bool
     * } $result
     * @param array<string, mixed> $row
     * @return array{
     *     hidden_widgets: list<string>,
     *     active_widgets: list<string>,
     *     layout: array<string, array{x: int, y: int, w: int, h: int}>,
     *     hide_tab_headers?: bool
     * }
     */
    private function applyWidgetRowConfig(array $result, array $row): array
    {
        $rawName = (string) ($row['widget_name'] ?? $row['rel_name'] ?? '');
        $domId = $this->normalizeWidgetId($rawName);
        $isActive = (int) ($row['is_active'] ?? 1) === 1;

        if (!$isActive) {
            $result['hidden_widgets'][] = $domId;
            $result['hidden_widgets'][] = $rawName;
        } else {
            $result['active_widgets'][] = $domId;
            $result['active_widgets'][] = $rawName;
            $result['hidden_widgets'] = array_values(array_filter(
                $result['hidden_widgets'],
                static fn(string $id): bool => $id !== $domId && $id !== $rawName
            ));
        }

        $result['layout'][$domId] = [
            'x' => (int) ($row['pos_x'] ?? 0),
            'y' => (int) ($row['pos_y'] ?? 0),
            'w' => (int) ($row['width'] ?? 6),
            'h' => (int) ($row['height'] ?? 6),
        ];

        if (!empty($row['widget_params'])) {
            $params = is_string($row['widget_params']) ? json_decode($row['widget_params'], true) : [];
            if (is_array($params) && isset($params['hide_tab_headers'])) {
                $result['hide_tab_headers'] = (bool) $params['hide_tab_headers'];
            }
        }

        return $result;
    }

    /**
     * Resolves and validates a table name strictly within the active tier prefix.
     */
    private function resolveActiveTierTable(string $baseName): ?string
    {
        $table = SqlIdentifierValidator::assertIdentifier($this->tablePrefix . $baseName, 'widget_config_table');
        if ($this->pdo === null) {
            return null;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [] ? $table : null;
    }

    private function resolveValidatedPrefix(?string $tablePrefix): string
    {
        $candidate = $tablePrefix !== null
            ? trim($tablePrefix)
            : trim((new TierPrefixResolver())->resolvePrefix());
        if (!in_array($candidate, self::VALID_PREFIXES, true)) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $candidate)
            );
        }

        return $candidate;
    }
}
