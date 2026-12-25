<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Schema;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Assistant\Infrastructure\Repository\SqlAiAtlasMetadataReader;
use App\Core\Engine\Application\Query\Clause\Filter\RelativeDateFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Compiles and caches a compact, high-density System & Engine API Atlas for the active `$tier`
 * and conversing human user's `PermissionContext` (`< 0.1 ms` cached read, zero N+1 SQL).
 *
 * @package App\Core\Assistant\Application\Schema
 */
final class TierAiAtlasCompiler implements ResettableCacheInterface
{
    private const int MAX_MEMORY_ENTRIES = 64;
    private const array TEMPORAL_UITYPES = [4001, 4002, 4003];
    private const array AUDIT_AND_PK_KEYS = [
        'id', 'created_at', 'updated_at', 'created_by', 'updated_by', 'special_access', 'owner',
    ];

    /** @var array<string, string> */
    private static array $memoryCache = [];

    private readonly SqlAiAtlasMetadataReader $reader;
    private readonly string $cacheBaseDir;

    public function __construct(
        PDO|SqlAiAtlasMetadataReader $metadataSource,
        private readonly PermissionGuard $permissionGuard,
        ?string $cacheBaseDir = null,
    ) {
        $this->reader = $metadataSource instanceof SqlAiAtlasMetadataReader
            ? $metadataSource
            : new SqlAiAtlasMetadataReader($metadataSource);
        $this->cacheBaseDir = rtrim(
            str_replace('\\', '/', $cacheBaseDir ?? (dirname(__DIR__, 5) . '/storage/cache')),
            '/'
        );
    }

    public static function resetMemoryState(): void
    {
        self::$memoryCache = [];
    }

    /** @return array<string, string> */
    public function resolveModuleRouteMap(AppTier $tier): array
    {
        return $this->reader->fetchModuleRouteMap($tier->prefix());
    }

    /** @param list<array<string, mixed>> $rawFields */
    public static function hasLockedMandatorySystemFields(array $rawFields): bool
    {
        foreach ($rawFields as $f) {
            $key = strtolower(trim((string) ($f['field_key'] ?? '')));
            $uiId = (int) ($f['uitype_id'] ?? 1001);
            if ($key === '' || in_array($key, self::AUDIT_AND_PK_KEYS, true) || $uiId === 1005) {
                continue;
            }
            $locked = (int) ($f['is_mandatory'] ?? 0) === 1
                && (int) ($f['is_system'] ?? 0) === 1
                && (int) ($f['is_readonly'] ?? 0) === 1;
            if ($locked && trim((string) ($f['default_value'] ?? '')) === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{
     *     id: int, name: string, row: array<string, mixed>, menu: ?string,
     *     fields: list<array<string, mixed>>, operations: list<string>
     * }>
     */
    public function collectPermittedModules(
        AppTier $tier, PermissionContext $ctx, ?AiHardPolicy $policy = null,
    ): array {
        $eff = $policy ?? AiHardPolicy::defaultsForTier($tier);
        return array_map(fn(array $it): array => $it + [
            'operations' => $this->resolveModuleOperations(
                $it['name'], strtolower(trim((string) ($it['row']['type'] ?? 'crud'))), $ctx, $eff, $it['fields']
            ),
        ], $this->collectVisibleModules($tier, $ctx, $eff));
    }

    public function compileAtlas(
        AppTier $tier, PermissionContext $humanContext, AiHardPolicy $policy, string $focusModule = '',
    ): string {
        $normFocus = strtolower(trim($focusModule));
        $cacheKey = $this->buildCacheKey($tier, $humanContext, $policy, $normFocus);
        if (BoundedLruMap::has(self::$memoryCache, $cacheKey)) {
            return (string) BoundedLruMap::get(self::$memoryCache, $cacheKey);
        }
        $diskFile = $this->resolveDiskCachePath($tier, $cacheKey);
        if ($diskFile !== null && is_readable($diskFile)) {
            $cachedText = (string) file_get_contents($diskFile);
            if ($cachedText !== '') {
                BoundedLruMap::put(self::$memoryCache, $cacheKey, $cachedText, self::MAX_MEMORY_ENTRIES, self::class);
                RuntimeMemoryRegistry::register(self::class);

                return $cachedText;
            }
        }
        $compiled = $this->buildFreshAtlas($tier, $humanContext, $policy, $normFocus);
        BoundedLruMap::put(self::$memoryCache, $cacheKey, $compiled, self::MAX_MEMORY_ENTRIES, self::class);
        RuntimeMemoryRegistry::register(self::class);
        $this->persistDiskCache($diskFile, $compiled);

        return $compiled;
    }

    private function buildFreshAtlas(
        AppTier $tier, PermissionContext $humanContext, AiHardPolicy $policy, string $focusModule,
    ): string {
        $dateTokens = implode(', ', RelativeDateFilterClauseBuilder::supportedColumnDateTokens());
        $grammarLines = [
            'AMMONLY ENGINE API & QUERYGENERATOR GRAMMAR (ACTIVE TIER: ' . $tier->value . ' ONLY):',
            '- Single-Tier Rule: You operate strictly inside tier "' . $tier->value . '". Never query or mutate '
            . 'other tiers directly. Use intent="switch_tier" only when explicitly asked to switch tier.',
            '- List & Count API: GET /api/v1/engine/{module} returns { total, status_counts, records } visible to '
            . 'the logged-in user (same visibility as clicking the Menu tab).',
            '- Fast Count Rule: When the user asks ONLY "how many" records exist, set endpoint_type="count" '
            . '(executes fields=id&limit=1 and returns exact "total" + "status_counts" instantly).',
            '- Multi-Query Batching: When a question spans multiple modules (e.g. users count AND recent logs), '
            . 'pass ALL needed reads together in the "queries" array in a single turn.',
            '- Column Filtering (filters map): {"field_key": "expression"} supports:',
            '  * Relative date tokens on :date fields: ' . $dateTokens,
            '  * Date ranges & operators on :date fields: "YYYY-MM-DD..YYYY-MM-DD", '
            . '">=YYYY-MM-DD HH:MM:SS", "<=YYYY-MM-DD", "=YYYY-MM-DD"',
            '  * Numeric & list filters: "10..50", ">=100", "<50", "1,2,3" (IN), "@me", "@null", "@not_null"',
            '- Sorting & Views: sort="field_key", dir="ASC"|"DESC", filter_id=<saved_view_id>.',
            '- Schema on Demand: Query endpoint_type="schema" before POST/PUT when picklist keys are needed.',
            '- Live Action Windows: Use intent="open_ui_action" with action_type="record_form" (prefills create/edit '
            . 'modal & resolves relation names/NIP automatically), "picklist_value" (opens dictionary editor with '
            . 'new option), "navigate_list" (opens filtered module view), or "print_pdf".',
        ];
        $catalogLines = $this->compilePermittedModuleLines($tier, $humanContext, $policy, $focusModule);

        return implode("\n", $grammarLines)
            . "\nPERMITTED MENU TABS & MODULES ON TIER " . $tier->value . ":\n"
            . ($catalogLines !== [] ? implode("\n", $catalogLines) : '- (none permitted for this account)')
            . $this->compilePicklistSection($tier, $humanContext, $policy);
    }

    private function compilePicklistSection(AppTier $tier, PermissionContext $ctx, AiHardPolicy $policy): string
    {
        $canManage = $tier->isControlPlane()
            && $policy->allowSchemaBuilder
            && $this->permissionGuard->canView($ctx, 'system_picklists');
        if (!$canManage) {
            return '';
        }
        $items = $this->reader->fetchEditablePicklists($tier->prefix());
        $hdr = "\nEDITABLE DICTIONARIES (system_picklists for action_type=\"picklist_value\"):\n";
        if ($items === []) {
            return $hdr . '- (no custom user dictionaries yet; use action_type="record_form" on '
                . 'module="system_picklists" to create a custom dictionary first)';
        }

        return $hdr . implode(', ', array_map(
            static fn(array $p): string => sprintf('%d:%s="%s"', $p['id'], $p['name'], $p['label']),
            $items
        ));
    }

    /** @return list<string> */
    private function compilePermittedModuleLines(
        AppTier $tier, PermissionContext $humanContext, AiHardPolicy $policy, string $focusModule,
    ): array {
        return array_map(
            fn(array $it): string => $this->formatModuleAtlasLine(
                $it['name'], $it['row'], $it['menu'], $it['fields'],
                $humanContext, $policy, $it['name'] === $focusModule
            ),
            $this->collectVisibleModules($tier, $humanContext, $policy)
        );
    }

    /**
     * @return list<array{
     *     id: int, name: string, row: array<string, mixed>, menu: ?string, fields: list<array<string, mixed>>
     * }>
     */
    private function collectVisibleModules(AppTier $tier, PermissionContext $ctx, AiHardPolicy $policy): array
    {
        $prefix = $tier->prefix();
        $modRows = $this->reader->fetchActiveModules($prefix);
        if ($modRows === []) {
            return [];
        }
        $menuMap = $this->reader->fetchMenuPathsByModule($prefix);
        $visible = [];
        $modIds = [];
        foreach ($modRows as $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            if (
                !$this->isModuleCandidateAllowed($name, $policy)
                || !$this->permissionGuard->canReadModule($this->hydrateModuleMetadata($tier, $row, $name), $ctx)
            ) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $visible[] = ['id' => $id, 'name' => $name, 'row' => $row];
            if ($id > 0) {
                $modIds[] = $id;
            }
        }
        $fieldsByModId = $this->reader->fetchFieldsBatch($prefix, $modIds);

        return array_map(static fn(array $it): array => [
            'id' => $it['id'], 'name' => $it['name'], 'row' => $it['row'],
            'menu' => $menuMap[$it['name']] ?? null, 'fields' => $fieldsByModId[$it['id']] ?? [],
        ], $visible);
    }

    private function isModuleCandidateAllowed(string $name, AiHardPolicy $policy): bool
    {
        return $name !== ''
            && !in_array($name, $policy->excludedModules, true)
            && ($policy->allowedModules === [] || in_array($name, $policy->allowedModules, true));
    }

    /** @param array<string, mixed> $row */
    private function hydrateModuleMetadata(AppTier $tier, array $row, string $name): ModuleMetadata
    {
        return new ModuleMetadata(
            id: (int) ($row['id'] ?? 0), type: (string) ($row['type'] ?? 'crud'), name: $name,
            label: (string) ($row['label'] ?? $name), routeUrl: (string) ($row['route_url'] ?? ('/' . $name)),
            apiEndpoint: '/api/v1/engine/' . $name, iconClass: '', version: '1.0.0', isActive: true, description: '',
            tableName: (string) ($row['table_name'] ?? ''), tableAlias: (string) ($row['table_alias'] ?? 'm'),
            primaryKey: 'id', tier: $tier->value
        );
    }

    /** @param array<string, mixed> $row @param list<array<string, mixed>> $rawFields */
    private function formatModuleAtlasLine(
        string $name, array $row, ?string $menuPath, array $rawFields,
        PermissionContext $ctx, AiHardPolicy $policy, bool $isFocus,
    ): string {
        $type = strtolower(trim((string) ($row['type'] ?? 'crud')));
        $ops = $this->resolveModuleOperations($name, $type, $ctx, $policy, $rawFields);
        $fields = $this->formatPermittedFields($name, $rawFields, $ctx, $isFocus);
        $rawRoute = trim((string) ($row['route_url'] ?? ''));
        $routeUrl = '/' . ltrim($rawRoute !== '' ? $rawRoute : ('/' . $name), '/');
        $menuPart = $menuPath !== null ? ' menu="' . $menuPath . '"' : '';
        $hasRouteInMenu = $menuPath !== null && str_contains($menuPath, '(' . $routeUrl . ')');
        $routePart = !$hasRouteInMenu ? ' route="' . $routeUrl . '"' : '';
        $fieldsPart = $fields !== [] ? ' fields=[' . implode(',', $fields) . ']' : '';

        return sprintf(
            '- mod="%s" label="%s"%s%s ops=[%s]%s',
            $name, (string) ($row['label'] ?? $name), $menuPart, $routePart, implode(',', $ops), $fieldsPart
        );
    }

    /**
     * @param list<array<string, mixed>> $rawFields
     * @return list<string>
     */
    private function resolveModuleOperations(
        string $name, string $type, PermissionContext $ctx, AiHardPolicy $policy, array $rawFields = [],
    ): array {
        $ops = ['GET'];
        if ($type !== 'crud' || AiHardPolicy::isImmutableReadOnlyModule($name)) {
            return $ops;
        }
        $canCreate = $name !== 'automation_cron'
            && !self::hasLockedMandatorySystemFields($rawFields)
            && $policy->allowCreate
            && $this->permissionGuard->canAction($ctx, 'create', $name);
        if ($canCreate) {
            $ops[] = 'POST';
        }
        if ($policy->allowUpdate && $this->permissionGuard->canAction($ctx, 'edit', $name)) {
            $ops[] = 'PUT';
        }
        if ($policy->allowDelete && $this->permissionGuard->canAction($ctx, 'delete', $name)) {
            $ops[] = 'DELETE';
        }

        return $ops;
    }

    /**
     * @param list<array<string, mixed>> $rawFields
     * @return list<string>
     */
    private function formatPermittedFields(
        string $moduleName, array $rawFields, PermissionContext $ctx, bool $isFocus,
    ): array {
        $limit = $isFocus ? 60 : 18;
        $out = [];
        foreach ($rawFields as $f) {
            if (count($out) >= $limit) {
                break;
            }
            $key = trim((string) ($f['field_key'] ?? ''));
            if ($key !== '' && $this->permissionGuard->canField($ctx, $moduleName, $key, 'read')) {
                $out[] = $this->formatSingleFieldToken($key, $f, $isFocus);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $f */
    private function formatSingleFieldToken(string $key, array $f, bool $isFocus): string
    {
        $uiId = (int) ($f['uitype_id'] ?? 1001);
        $polyTargets = $uiId === 7008 ? $this->formatPolyTargetsSuffix((string) ($f['relation_module'] ?? '')) : '';
        if ($isFocus) {
            $cleanLbl = trim(str_replace(['"', '[', ']', "\r", "\n"], '', (string) ($f['label'] ?? '')));
            $lblPart = $cleanLbl !== '' ? sprintf('("%s"%s)', $cleanLbl, $polyTargets) : $polyTargets;

            return sprintf('%s:%d%s', $key, $uiId, $lblPart);
        }
        if ($polyTargets !== '') {
            return $key . ':poly' . $polyTargets;
        }

        return (in_array($uiId, self::TEMPORAL_UITYPES, true) || str_ends_with($key, '_at')) ? ($key . ':date') : $key;
    }

    private function formatPolyTargetsSuffix(string $rawRelMod): string
    {
        $clean = trim($rawRelMod);
        if ($clean === '') {
            return '';
        }
        $decoded = (str_starts_with($clean, '[') && str_ends_with($clean, ']')) ? json_decode($clean, true) : null;
        $mods = is_array($decoded) ? $decoded : explode(',', $clean);
        $slugs = array_values(array_filter(array_map(static fn(mixed $m): string => trim((string) $m), $mods)));

        return $slugs !== [] ? '(' . implode('|', $slugs) . ')' : '';
    }

    private function buildCacheKey(
        AppTier $tier, PermissionContext $ctx, AiHardPolicy $policy, string $focusModule,
    ): string {
        $raw = implode('|', [
            $this->reader->connectionId(), $tier->value,
            $this->readEpoch($tier, 'tier_api_epoch.txt'), $this->readEpoch($tier, 'actor_perm_epoch.txt'),
            (int) ($ctx->actorProfileId ?? 0), (int) ($ctx->actorAccessId ?? 0),
            $ctx->isSuperuser ? '1' : '0', (int) ($ctx->actorCompanyId ?? 0),
            $focusModule, json_encode($policy->toArray()),
        ]);

        return hash('sha256', $raw);
    }

    private function readEpoch(AppTier $tier, string $fileName): int
    {
        $path = SafeStoragePathResolver::resolve($this->cacheBaseDir, 'tier_' . $tier->value . '/' . $fileName);
        $val = ($path !== null && is_readable($path)) ? trim((string) file_get_contents($path)) : '';

        return ctype_digit($val) && (int) $val > 0 ? (int) $val : 1;
    }

    private function resolveDiskCachePath(AppTier $tier, string $cacheKey): ?string
    {
        return $this->reader->isMysqlDriver()
            ? SafeStoragePathResolver::resolve(
                $this->cacheBaseDir,
                'tier_' . $tier->value . '/ai_atlas_' . substr($cacheKey, 0, 32) . '.cache'
            )
            : null;
    }

    private function persistDiskCache(?string $diskFile, string $compiled): void
    {
        $dir = $diskFile !== null ? dirname($diskFile) : null;
        if ($diskFile === null || ($dir !== null && !is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            return;
        }
        if (@file_put_contents($diskFile, $compiled, LOCK_EX) !== false) {
            @chmod($diskFile, 0600);
        }
    }
}
