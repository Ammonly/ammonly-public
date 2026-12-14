<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Cache\CachedMetadataRepository;
use App\Core\Engine\Infrastructure\Cache\RequestScopedMetadataCache;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System Level Resolver.
 *
 * Manages operational system levels (`panel`, `helpdesk`, `crm`, `shop`) across panel-managed
 * modules, dynamically adjusting database tables and foreign keys from `*_core_module_records`.
 */
final readonly class SystemLevelResolver implements SystemLevelResolverInterface
{
    public const string DEFAULT_LEVEL = 'panel';
    private const string SYSTEM_SEGMENT = '/system';

    /** @var list<string> Scoped table suffixes adapted dynamically across all registered tiers. */
    private const array SCOPED_RELATION_SUFFIXES = [
        'core_module_records', 'core_section_records', 'core_field_records', 'core_filter_records',
        'core_prefix_records', 'core_picklist_records', 'core_picklist_value_records', 'core_tag_records',
        'core_tag_value_records', 'core_uitype_records', 'core_layout_widgets', 'core_menu_records',
        'core_view_template_records', 'core_widget_records', 'core_relation_grid_records', 'core_grid_tab_records',
        'core_action_records', 'core_api_methods', 'core_tier_api_methods', 'core_language_records',
        'core_settings_records', 'mod_categories_records', 'mod_structure_records', 'mod_profiles_records',
        'mod_access_records', 'mod_cron_records', 'mod_user_sessions', 'mod_integrations_records',
        'mod_workflows_records', 'mod_mail_template_records', 'mod_pdf_template_records', 'mod_checklist_records',
        'mod_ai_threads_records', 'mod_ai_proposals_records', 'logs_user_auth_records', 'logs_audit_guest_records',
        'logs_audit_create_records', 'logs_audit_read_records', 'logs_audit_update_records',
        'logs_audit_delete_records', 'logs_audit_actions_records', 'logs_api_requests_records', 'logs_ai_chat_records',
        'mod_mail_reputation_records', 'logs_mail_reputation_records', 'logs_ksef_sync_records',
    ];
    private const array TIER_UI_STYLES = [
        'panel'    => ['label' => 'Panel', 'color' => '#0d6efd', 'icon' => 'bi bi-shield-lock'],
        'helpdesk' => ['label' => 'Helpdesk', 'color' => '#fd7e14', 'icon' => 'bi bi-headset'],
        'crm'      => ['label' => 'CRM', 'color' => '#198754', 'icon' => 'bi bi-building'],
        'shop'     => ['label' => 'Shop', 'color' => '#6f42c1', 'icon' => 'bi bi-cart3'],
    ];

    private string $tablePrefix;

    public function __construct(private ?PDO $pdo = null, ?string $tablePrefix = null)
    {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function isLevelScopedModule(string $moduleName): bool
    {
        return SqlModuleCatalogReader::isPanelManagedModule($moduleName, $this->pdo, $this->tablePrefix);
    }

    public static function resolveSessionLevel(?string $tablePrefix = null): ?string
    {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $session = $prefix === AppTier::PREFIX_PANEL
            ? \App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator::getActiveSession() : null;
        if ($session === null) {
            return null;
        }
        $val = ReleasedSessionValueReader::read(
            $session,
            \App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface::SESSION_KEY
        );
        if (!is_string($val) || trim($val) === '') {
            return null;
        }

        return AppTier::tryFromProfile($val)->value ?? strtolower(trim($val));
    }

    public static function extractRequestTier(?ServerRequestInterface $request): ?string
    {
        if ($request !== null) {
            $q = $request->getQueryParams();
            $raw = $q['tier'] ?? $q['level'] ?? $q['scope'] ?? $q['target_tier'] ?? null;
            if (is_string($raw) && trim($raw) !== '') {
                return trim($raw);
            }
            $hdr = trim($request->getHeaderLine('X-Admin-Tier'));
            if ($hdr !== '') {
                return $hdr;
            }
        }

        return self::resolveSessionLevel();
    }

    public static function resolveEffectiveLevel(?string $explicitLevel = null, ?string $tablePrefix = null): string
    {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if ($explicitLevel !== null && trim($explicitLevel) !== '') {
            $clean = strtolower(trim($explicitLevel));
            $tier = AppTier::tryFromProfile($clean);
            $session = \App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator::getActiveSession();
            if ($prefix === AppTier::PREFIX_PANEL && $tier !== null && $session !== null && $session->isActive()) {
                $session->set(
                    \App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface::SESSION_KEY,
                    $tier->value
                );
            }

            return $tier !== null ? $tier->value : $clean;
        }

        return self::resolveSessionLevel($prefix) ?? AppTier::tryFromPrefix($prefix)->value;
    }

    public static function resolveModuleLookupName(
        string $moduleName,
        ?string $level,
        MetadataRepositoryInterface $metadata
    ): string {
        $effectiveLevel = ($level !== null && trim($level) !== '')
            ? $level : self::resolveSessionLevel(AppTier::PREFIX_PANEL);
        if (($effectiveLevel ?? '') === '') {
            return $moduleName;
        }
        $isSql = $metadata instanceof SqlMetadataRepository
            || $metadata instanceof CachedMetadataRepository || $metadata instanceof RequestScopedMetadataCache;

        return $isSql ? SqlModuleCatalogReader::resolveScopedSystemKey($moduleName, $effectiveLevel) : $moduleName;
    }

    public static function resolveCrossTierInstance(?string $level): ?UserInstance
    {
        $effectiveLevel = ($level !== null && trim($level) !== '') ? trim($level) : self::resolveSessionLevel();
        $targetTier = ($effectiveLevel !== null && $effectiveLevel !== '')
            ? AppTier::tryFromProfile($effectiveLevel) : null;
        $activeTier = (new TierPrefixResolver())->resolveTier();
        if ($targetTier === null || !$activeTier->isControlPlane() || $targetTier->isControlPlane()) {
            return null;
        }
        $isTestEnv = AppSecretKeyResolver::resolveEnvValue('APP_ENV') === 'test';
        $paired = !$isTestEnv ? self::resolvePairedCrossTierInstance($targetTier) : null;
        if ($paired !== null) {
            return $paired;
        }
        $allowTestHttp = AppSecretKeyResolver::resolveEnvValue('AMMONLY_ENABLE_CROSS_TIER_HTTP_IN_TEST') === '1';
        $baseUrl = ($isTestEnv && !$allowTestHttp) ? '' : AppUrlResolver::resolveBaseUrl();

        return $baseUrl === '' ? null : new UserInstance(
            id: $targetTier->tierId(), name: $targetTier->displayName(), environment: 'production',
            apiBaseUrl: $baseUrl . '/api/v1/' . $targetTier->folderName() . self::SYSTEM_SEGMENT,
            apiBearerToken: '', isActive: true, useInterTierSignatureAuth: true,
        );
    }

    private static function resolvePairedCrossTierInstance(AppTier $targetTier): ?UserInstance
    {
        $peerStore = new ClusterPeerKeyStore();
        $peer = $peerStore->getPeer($targetTier);
        $peerUrl = is_array($peer) ? rtrim(trim((string) ($peer['api_base_url'] ?? '')), '/') : '';
        if ($peerUrl === '') {
            return null;
        }
        $sysUrl = str_ends_with($peerUrl, self::SYSTEM_SEGMENT) ? $peerUrl : ($peerUrl . self::SYSTEM_SEGMENT);

        return new UserInstance(
            id: $targetTier->tierId(), name: $targetTier->displayName(), environment: 'production',
            apiBaseUrl: $sysUrl, apiBearerToken: (string) ($peerStore->resolvePairedBearerToken($targetTier) ?? ''),
            isActive: true, useInterTierSignatureAuth: true,
        );
    }

    /**
     * Builds the canonical System-plane endpoint (`/api/v1/{tier}/system/...`), including `Panel -> Panel`.
     */
    public static function resolveSystemPlaneEndpoint(AppTier $targetTier, string $subPath = ''): string
    {
        $clean = ltrim(trim($subPath), '/');
        if (str_starts_with($clean, 'api/v1/')) {
            $clean = substr($clean, strlen('api/v1/'));
        }
        $tierAlt = implode('|', array_map(static fn(string $n): string => preg_quote($n, '#'), TierRegistry::names()));
        $clean = (string) preg_replace('#^(?:' . $tierAlt . ')/#', '', $clean);
        if (str_starts_with($clean, 'system/')) {
            $clean = substr($clean, strlen('system/'));
        } elseif ($clean === 'system') {
            $clean = '';
        }

        return '/api/v1/' . $targetTier->folderName() . self::SYSTEM_SEGMENT . ($clean !== '' ? '/' . $clean : '');
    }

    /** {@inheritdoc} */
    public function resolvePrefix(string $level): string
    {
        $normalized = strtolower(trim($level));
        if ($normalized === '') {
            $sessionLevel = self::resolveSessionLevel($this->tablePrefix);

            return $sessionLevel !== null
                ? (TierRegistry::descriptor($sessionLevel)->prefix
                    ?? AppTier::tryFromProfile($sessionLevel)?->prefix()
                    ?? $this->tablePrefix)
                : $this->tablePrefix;
        }

        return TierRegistry::descriptor($normalized)->prefix
            ?? AppTier::tryFromProfile($normalized)?->prefix()
            ?? AppTier::PREFIX_PANEL;
    }

    /** {@inheritdoc} */
    public function resolveTableName(ModuleMetadata $module, string $level): string
    {
        if (!$module->isPanelManaged() && !$this->isLevelScopedModule($module->name)) {
            return $module->tableName;
        }

        return $this->prefixBaseTable($module->tableName, $this->resolvePrefix($level));
    }

    /** {@inheritdoc} */
    public function adaptFieldsForLevel(array $fields, string $level): array
    {
        $targetPrefix = $this->resolvePrefix($level);
        $targetUserTable = AppTier::fromPrefix($targetPrefix)->usersTable();
        $adapted = [];

        foreach ($fields as $field) {
            if ($field->hasRelation() && $field->relationTable !== null) {
                $mappedTable = $this->resolveAdaptedRelationTable(
                    $field->relationTable, $targetPrefix, $targetUserTable
                );
                if ($mappedTable !== null) {
                    $adapted[] = $field->withRelationTable(
                        $mappedTable,
                        $this->rewriteColumnExpressionPrefixes($field->columnExpression, $targetPrefix)
                    );
                    continue;
                }
            }
            $adapted[] = $field;
        }

        return $adapted;
    }

    private function rewriteColumnExpressionPrefixes(string $expression, string $targetPrefix): string
    {
        [$from, $to] = [[], []];
        foreach (TierRegistry::prefixes() as $pfx) {
            if ($pfx !== $targetPrefix) {
                array_push(
                    $from,
                    $pfx . 'rel_users_structure',
                    $pfx . 'mod_structure_records',
                    $pfx . 'mod_users_records'
                );
                array_push(
                    $to,
                    $targetPrefix . 'rel_users_structure',
                    $targetPrefix . 'mod_structure_records',
                    $targetPrefix . 'mod_users_records'
                );
            }
        }

        return $from !== [] ? str_replace($from, $to, $expression) : $expression;
    }

    /** {@inheritdoc} */
    public function getAvailableLevels(): array
    {
        if ($this->pdo !== null) {
            $moduleTierRows = $this->fetchPicklistLevels('module_tier');
            if ($moduleTierRows !== []) {
                return $this->mergeMissingRegisteredTiers($moduleTierRows);
            }
            $legacyRows = $this->fetchPicklistLevels('system_level');
            if ($legacyRows !== []) {
                return $legacyRows;
            }
        }

        return $this->buildRegistryFallbackLevels();
    }

    /** @return list<array{value: string, label: string, color: ?string, icon: ?string}> */
    private function fetchPicklistLevels(string $picklistName): array
    {
        if ($this->pdo === null) {
            return [];
        }
        try {
            $pk = $this->tablePrefix . 'core_picklist_records';
            $val = $this->tablePrefix . 'core_picklist_value_records';
            $where = $picklistName === 'module_tier' ? '(p.`id` = 191 OR p.`name` = :name)' : 'p.`name` = :name';
            $stmt = $this->pdo->prepare(
                "SELECT v.`value`, v.`label`, v.`color`, v.`icon_class` AS `icon` FROM `{$pk}` p "
                . "JOIN `{$val}` v ON v.`picklist_id` = p.`id` WHERE {$where} AND v.`is_active` = 1 "
                . 'AND v.`is_pending_delete` = 0 ORDER BY v.`sort_order` ASC'
            );
            if ($stmt !== false) {
                $stmt->execute([':name' => $picklistName]);
            }
            /** @var list<array{value: string, label: string, color: ?string, icon: ?string}> */
            return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    /**
     * @param list<array{value: string, label: string, color: ?string, icon: ?string}> $rows
     * @return list<array{value: string, label: string, color: ?string, icon: ?string}>
     */
    private function mergeMissingRegisteredTiers(array $rows): array
    {
        $seen = array_fill_keys(array_map(static fn(array $r): string => (string) $r['value'], $rows), true);
        foreach ($this->buildRegistryFallbackLevels() as $fallback) {
            if (!isset($seen[$fallback['value']])) {
                $rows[] = $fallback;
            }
        }

        return $rows;
    }

    /** @return list<array{value: string, label: string, color: ?string, icon: ?string}> */
    private function buildRegistryFallbackLevels(): array
    {
        $levels = [];
        foreach (TierRegistry::all() as $desc) {
            $style = self::TIER_UI_STYLES[$desc->name] ?? ['color' => '#0ca678', 'icon' => 'bi bi-layers'];
            $levels[] = [
                'value' => $desc->name,
                'label' => $style['label'] ?? $desc->label,
                'color' => $style['color'],
                'icon'  => $style['icon'],
            ];
        }

        return $levels;
    }

    private function prefixBaseTable(string $baseName, string $targetPrefix): string
    {
        if (TierRegistry::extractTablePrefix($baseName) !== null) {
            return TierRegistry::replaceTablePrefix($baseName, $targetPrefix);
        }

        return preg_match('/^[a-z]_(.+)$/', $baseName, $m) === 1 ? $targetPrefix . $m[1] : $baseName;
    }

    private function resolveAdaptedRelationTable(
        string $relationTable,
        string $targetPrefix,
        string $targetUserTable,
    ): ?string {
        if (str_ends_with($relationTable, 'mod_users_records') || str_ends_with($relationTable, 'users_records')) {
            return $targetUserTable;
        }
        $srcPrefix = TierRegistry::extractTablePrefix($relationTable);
        $suffix = $srcPrefix !== null
            ? substr($relationTable, strlen($srcPrefix))
            : (string) preg_replace('/^[a-z]_/', '', $relationTable, 1);

        return in_array($suffix, self::SCOPED_RELATION_SUFFIXES, true) ? $targetPrefix . $suffix : null;
    }
}
