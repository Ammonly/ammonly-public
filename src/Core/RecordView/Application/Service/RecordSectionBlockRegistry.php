<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PolymorphicRelationManager;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordView\Domain\Model\RecordLayoutArchetype;
use App\Core\RecordView\Domain\Model\RecordSectionBlockDescriptor;
use App\Core\RecordView\Infrastructure\Repository\SqlRecordViewBlockPreferenceRepository;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Dynamic registry for composable 360° record view blocks
 * (auto-discovered `1:M` & `M:M` relations, field sections, and system communication/analytics cards).
 *
 * @package App\Core\RecordView\Application\Service
 */
final readonly class RecordSectionBlockRegistry
{
    public const array CENTER_ACTIVITY_MODULES = [];

    public const array PORTFOLIO_STREAM_MODULES = ['calendar', 'emails', 'comments'];

    public const array DEFAULT_PINNED_RELATIONS = [
        'calendar', 'contacts', 'opportunities', 'quotes', 'orders', 'proforma_invoices',
        'invoices', 'cost_invoices', 'invoice_payments', 'contracts', 'deliveries', 'shipments',
        'tickets', 'projects', 'project_stages', 'project_tasks', 'documents', 'work_time',
        'emails', 'comments',
    ];

    private Relation360CatalogLoader $catalog;
    private SqlRecordViewBlockPreferenceRepository $prefRepo;
    private RecordViewPreferenceSanitizer $sanitizer;

    public function __construct(
        ?Relation360CatalogLoader $catalog = null,
        ?SqlRecordViewBlockPreferenceRepository $prefRepo = null,
        ?RecordViewPreferenceSanitizer $sanitizer = null,
    ) {
        $this->catalog = $catalog ?? new Relation360CatalogLoader();
        $this->prefRepo = $prefRepo ?? new SqlRecordViewBlockPreferenceRepository();
        $this->sanitizer = $sanitizer ?? new RecordViewPreferenceSanitizer();
    }

    /** @param array<string, mixed> $viewConfig @param array<string, mixed> $userPrefs @return array<string, mixed> */
    public function resolveEffectiveConfig(
        array $viewConfig, array $userPrefs = [],
        RecordLayoutArchetype $defaultArchetype = RecordLayoutArchetype::WorkspaceThreeColumn,
    ): array {
        return $this->sanitizer->sanitizeEffectiveConfig($viewConfig, $userPrefs, $defaultArchetype);
    }

    /** @param array<string, mixed> $effectiveConfig @return list<RecordSectionBlockDescriptor> */
    public function discoverAuthorizedBlocks(
        PDO $pdo, string $prefix, string $moduleName,
        PermissionContext $context, PermissionGuard $guard, array $effectiveConfig = [],
    ): array {
        if (!$context->isAuthenticated() || !$guard->canView($context, 'module', $moduleName)) {
            return [];
        }

        $safePrefix = TierRegistry::isValidPrefix(trim($prefix)) ? trim($prefix) : AppTier::panel()->prefix();
        $rawArch = $effectiveConfig['layout_archetype'] ?? null;
        $archetype = RecordLayoutArchetype::fromConfigValue(is_string($rawArch) ? $rawArch : null);
        $hidden = $this->extractArrayConfig($effectiveConfig, 'hidden_blocks');
        $zones = $this->extractArrayConfig($effectiveConfig, 'block_zones');
        $blocks = $this->buildSystemBlocks($moduleName, $archetype, $hidden, $zones);
        $modRow = $this->catalog->findActiveModuleRow($pdo, $safePrefix, $moduleName);
        $moduleId = (int) ($modRow['id'] ?? 0);
        if ($moduleId <= 0) {
            return $blocks;
        }
        $relTargets = $this->discoverAuthorizedRelationTargets(
            $pdo, $safePrefix, $moduleId, $moduleName, $context, $guard
        );

        return [
            ...$blocks,
            ...$this->buildRelationBlockDescriptors($relTargets, $archetype, $effectiveConfig, $zones, $hidden),
            ...$this->buildSectionBlocks($pdo, $safePrefix, $moduleId, $archetype, $zones, $hidden),
        ];
    }

    /**
     * @param list<array{target_module: string, label: string, icon_class: string}> $relTargets
     * @param array<string, mixed> $effectiveConfig
     * @param array<string, string> $zones
     * @param list<string> $hidden
     * @return list<RecordSectionBlockDescriptor>
     */
    private function buildRelationBlockDescriptors(
        array $relTargets, RecordLayoutArchetype $archetype, array $effectiveConfig, array $zones, array $hidden,
    ): array {
        $pinnedRels = is_array($effectiveConfig['pinned_relations'] ?? null)
            ? $effectiveConfig['pinned_relations'] : self::DEFAULT_PINNED_RELATIONS;
        $modes = $this->extractArrayConfig($effectiveConfig, 'display_modes');
        $emptyMap = $this->extractArrayConfig($effectiveConfig, 'empty_behaviors');
        $hasExplicitPinned = !empty($effectiveConfig['has_explicit_pinned']);
        usort($relTargets, static function (array $a, array $b) use ($pinnedRels): int {
            $pA = array_search($a['target_module'], $pinnedRels, true);
            $pB = array_search($b['target_module'], $pinnedRels, true);
            return (is_int($pA) ? $pA : 999) <=> (is_int($pB) ? $pB : 999);
        });
        $out = [];
        foreach ($relTargets as $i => $r) {
            $tMod = $r['target_module'];
            $key = 'relation:' . $tMod;
            $out[] = new RecordSectionBlockDescriptor(
                blockKey: $key, category: 'relation', label: $r['label'], iconClass: $r['icon_class'],
                zone: $zones[$key] ?? $archetype->defaultRelationsZone(), sortOrder: 40 + ($i * 10),
                isPinned: !$hasExplicitPinned || in_array($tMod, $pinnedRels, true),
                isVisible: !in_array($key, $hidden, true), displayMode: $modes[$key] ?? 'cards',
                emptyBehavior: $emptyMap[$key] ?? 'card', targetModule: $tMod,
            );
        }
        return $out;
    }

    /** @param array<string, mixed> $cfg @return array<mixed, mixed> */
    private function extractArrayConfig(array $cfg, string $key): array
    {
        return is_array($cfg[$key] ?? null) ? $cfg[$key] : [];
    }

    /** @param array<string, string> $zones @param list<string> $hidden @return list<RecordSectionBlockDescriptor> */
    private function buildSectionBlocks(
        PDO $pdo, string $prefix, int $moduleId, RecordLayoutArchetype $arch, array $zones, array $hidden,
    ): array {
        $defSecZone = $arch === RecordLayoutArchetype::WorkspaceThreeColumn ? 'left_profile' : 'main_col';
        $out = [];
        foreach ($this->loadModuleSections($pdo, $prefix, $moduleId) as $sIdx => $sec) {
            $sName = strtolower(trim((string) ($sec['name'] ?? '')));
            if ($sName === '') {
                continue;
            }
            $sKey = 'section:' . $sName;
            $out[] = new RecordSectionBlockDescriptor(
                blockKey: $sKey, category: 'section', label: (string) ($sec['label'] ?? ucfirst($sName)),
                iconClass: (string) ($sec['icon_class'] ?? 'bi bi-layout-text-sidebar'),
                zone: $zones[$sKey] ?? $defSecZone, sortOrder: 200 + ($sIdx * 10),
                isPinned: true, isVisible: !in_array($sKey, $hidden, true),
            );
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function readUserPreferences(?PDO $pdo, string $pfx, int $uid, string $mod, string $slug): array
    {
        return $this->prefRepo->read($pdo, $pfx, $uid, $mod, $slug);
    }

    /** @param array<string, mixed> $prefs */
    public function saveUserPreferences(?PDO $pdo, string $pfx, int $uid, string $mod, string $slug, array $prefs): void
    {
        $this->prefRepo->save($pdo, $pfx, $uid, $mod, $slug, $prefs);
    }

    public function resetUserPreferences(?PDO $pdo, string $pfx, int $uid, string $mod, string $slug): void
    {
        $this->prefRepo->reset($pdo, $pfx, $uid, $mod, $slug);
    }

    private function buildSystemBlocks(
        string $moduleName, RecordLayoutArchetype $arch, array $hidden, array $zones,
    ): array {
        $leftZone = $arch === RecordLayoutArchetype::WorkspaceThreeColumn ? 'left_profile' : 'main_col';
        $streamZone = $arch->defaultStreamZone();
        $relZone = $arch->defaultRelationsZone();
        $defs = [
            ['system:key_fields', 'Key Record Fields', 'bi bi-card-heading', $leftZone, 10],
            ['system:kpi_strip', 'Key Metrics Strip', 'bi bi-graph-up-arrow', $streamZone, 10],
            ['system:timeline_360', 'Communication & Timeline', 'bi bi-chat-left-dots', $streamZone, 20],
            ['system:process_checklist', 'Process Checklist', 'bi bi-ui-checks', $relZone, 10],
        ];
        if ($arch !== RecordLayoutArchetype::WorkspaceThreeColumn) {
            $defs[] = ['system:upcoming_tasks', 'Calendar', 'bi bi-calendar2-check', $relZone, 20];
        }
        if (in_array(strtolower($moduleName), ['automation_cron', 'cron'], true)) {
            $defs[] = ['system:cron_activity', 'CRON Execution Chart', 'bi bi-cpu', $streamZone, 15];
        }
        $out = [];
        foreach ($defs as [$key, $label, $icon, $defZone, $sort]) {
            $out[] = new RecordSectionBlockDescriptor(
                blockKey: $key, category: 'system', label: $label, iconClass: $icon,
                zone: $zones[$key] ?? $defZone, sortOrder: $sort, isPinned: true,
                isVisible: !in_array($key, $hidden, true),
            );
        }
        return $out;
    }

    /** @return list<array{target_module: string, label: string, icon_class: string}> */
    private function discoverAuthorizedRelationTargets(
        PDO $pdo, string $prefix, int $srcModuleId, string $srcModuleName,
        PermissionContext $context, PermissionGuard $guard,
    ): array {
        $seen = [];
        $items = [];
        $srcRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $srcModuleName);
        $srcType = strtolower(trim((string) ($srcRow['type'] ?? 'crud')));
        foreach ($this->catalog->load1mDefinitions($pdo, $prefix, $srcModuleId) as $def) {
            $tMod = strtolower(trim((string) ($def['target_name'] ?? '')));
            $modLbl = trim((string) ($def['target_module_label'] ?? ''));
            $lbl = $modLbl !== '' ? $modLbl : (string) ($def['label'] ?? ucfirst($tMod));
            $icon = (string) ($def['target_icon'] ?? 'bi bi-folder2');
            $this->tryAddTarget($pdo, $prefix, $items, $seen, [$tMod, $lbl, $icon], $context, $guard);
        }
        foreach ($this->catalog->loadMmDefinitions($pdo, $prefix, $srcModuleId) as $mm) {
            $peerIds = $this->extractMmPeerIds($mm);
            foreach (array_map('intval', $peerIds) as $tid) {
                $tRow = $this->catalog->findActiveModuleRowById($pdo, $prefix, $tid);
                $tMod = strtolower(trim((string) ($tRow['name'] ?? '')));
                $lbl = (string) ($tRow['label'] ?? $mm['label'] ?? ucfirst($tMod));
                $icon = (string) ($tRow['icon_class'] ?? 'bi bi-link-45deg');
                $this->tryAddTarget($pdo, $prefix, $items, $seen, [$tMod, $lbl, $icon], $context, $guard);
            }
        }
        $polySources = (new PolymorphicRelationManager($prefix))
            ->discoverPolymorphicSourcesTargeting($pdo, $srcModuleName, null, $prefix);
        foreach ($polySources as $poly) {
            $tMod = strtolower(trim((string) ($poly['name'] ?? '')));
            $lbl = (string) ($poly['label'] ?? ucfirst($tMod));
            $icon = (string) ($poly['icon'] ?? 'bi bi-link-45deg');
            $this->tryAddTarget($pdo, $prefix, $items, $seen, [$tMod, $lbl, $icon], $context, $guard);
        }
        if ($srcType !== 'log' && $srcModuleName !== 'comments') {
            $cmmRow = $this->catalog->findActiveModuleRow($pdo, $prefix, 'comments');
            if ($cmmRow !== null) {
                $cmmLbl = (string) ($cmmRow['label'] ?? 'Comments');
                $cmmIcon = (string) ($cmmRow['icon_class'] ?? 'bi bi-chat-dots');
                $this->tryAddTarget($pdo, $prefix, $items, $seen, ['comments', $cmmLbl, $cmmIcon], $context, $guard);
            }
        }

        return $items;
    }

    /**
     * @param list<array{target_module: string, label: string, icon_class: string}> $items
     * @param array<string, bool>                                                   $seen
     * @param array{0: string, 1: string, 2: string}                                $targetSpec
     */
    private function tryAddTarget(
        PDO $pdo, string $prefix, array &$items, array &$seen, array $targetSpec,
        PermissionContext $ctx, PermissionGuard $guard,
    ): void {
        [$tMod, $label, $icon] = $targetSpec;
        if ($tMod === '' || isset($seen[$tMod])) {
            return;
        }
        $modRow = $this->catalog->findActiveModuleRow($pdo, $prefix, $tMod);
        $isFullModule = $modRow !== null
            && strtolower(trim((string) ($modRow['type'] ?? 'crud'))) !== 'log'
            && ((string) ($modRow['table_name'] ?? '') !== ''
                || $this->catalog->resolvePhysicalTable($pdo, $prefix, $tMod, $modRow) !== null);
        if ($isFullModule && $guard->canView($ctx, 'module', $tMod)) {
            $seen[$tMod] = true;
            $items[] = ['target_module' => $tMod, 'label' => $label, 'icon_class' => $icon];
        }
    }

    /**
     * @param array<string, mixed> $mm
     * @return array<mixed>
     */
    private function extractMmPeerIds(array $mm): array
    {
        if (is_array($mm['_peer_module_ids'] ?? null)) {
            return $mm['_peer_module_ids'];
        }
        $decoded = json_decode((string) ($mm['target_module_ids'] ?? '[]'), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return list<array<string, mixed>> */
    private function loadModuleSections(PDO $pdo, string $prefix, int $moduleId): array
    {
        $secTable = $prefix . 'core_section_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $secTable);
        if ($cols === []) {
            return [];
        }
        $activeClause = isset($cols['special_access']) ? '`special_access` = 1' : '`is_active` = 1';

        return $this->catalog->safeFetch(
            $pdo,
            'SELECT `name`, `label`, `icon_class` FROM ' . SqlIdentifierValidator::quote($secTable)
            . " WHERE `module_id` = :mid AND {$activeClause} ORDER BY `sort_order` ASC, `id` ASC",
            [':mid' => $moduleId]
        );
    }
}
