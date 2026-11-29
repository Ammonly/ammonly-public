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

    /** @var array<string, string> Mapping of canonical tier level to table prefix. */
    private const array LEVEL_PREFIX_MAP = [
        'panel'    => AppTier::PREFIX_PANEL,
        'helpdesk' => AppTier::PREFIX_HELPDESK,
        'crm'      => AppTier::PREFIX_CRM,
        'shop'     => AppTier::PREFIX_SHOP,
    ];

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function isLevelScopedModule(string $moduleName): bool
    {
        return SqlModuleCatalogReader::isPanelManagedModule($moduleName, $this->pdo, $this->tablePrefix);
    }

    /**
     * Resolves the active tier code stored in the Panel administrator session, if active.
     */
    public static function resolveSessionLevel(?string $tablePrefix = null): ?string
    {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $session = $prefix === AppTier::PREFIX_PANEL
            ? \App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator::getActiveSession()
            : null;
        if ($session === null || !$session->isActive()) {
            return null;
        }
        $val = $session->get(
            \App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface::SESSION_KEY
        );
        if (!is_string($val) || trim($val) === '') {
            return null;
        }
        $tier = AppTier::tryFromProfile($val);

        return $tier !== null ? $tier->value : strtolower(trim($val));
    }

    /**
     * Resolves the effective system level from explicit parameter, active Panel session, or default tier.
     */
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

        $sessionLevel = self::resolveSessionLevel($prefix);
        if ($sessionLevel !== null) {
            return $sessionLevel;
        }

        return AppTier::tryFromPrefix($prefix)->value;
    }

    /**
     * Resolves tier-qualified lookup module name for multi-tier mapped modules when backed by SQL metadata.
     */
    public static function resolveModuleLookupName(
        string $moduleName,
        ?string $level,
        MetadataRepositoryInterface $metadata
    ): string {
        $effectiveLevel = ($level !== null && trim($level) !== '')
            ? $level
            : self::resolveSessionLevel(AppTier::PREFIX_PANEL);
        if (($effectiveLevel ?? '') === '') {
            return $moduleName;
        }
        if (
            $metadata instanceof SqlMetadataRepository
            || $metadata instanceof CachedMetadataRepository
            || $metadata instanceof RequestScopedMetadataCache
        ) {
            return SqlModuleCatalogReader::resolveScopedSystemKey($moduleName, $effectiveLevel);
        }

        return $moduleName;
    }

    /**
     * Resolves a remote UserInstance when Panel operates on another tier (helpdesk, crm, shop) via REST API.
     */
    public static function resolveCrossTierInstance(?string $level): ?UserInstance
    {
        $effectiveLevel = ($level !== null && trim($level) !== '')
            ? trim($level)
            : self::resolveSessionLevel();
        $targetTier = ($effectiveLevel !== null && $effectiveLevel !== '')
            ? AppTier::tryFromProfile($effectiveLevel)
            : null;
        $activeTier = (new TierPrefixResolver())->resolveTier();
        if ($targetTier === null || !$activeTier->isPanel() || $targetTier->isPanel()) {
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
            id: $targetTier->tierId(),
            name: $targetTier->displayName(),
            environment: 'production',
            apiBaseUrl: $baseUrl . '/api/v1/' . $targetTier->folderName() . self::SYSTEM_SEGMENT,
            apiBearerToken: '',
            isActive: true,
            useInterTierSignatureAuth: true,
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
            id: $targetTier->tierId(),
            name: $targetTier->displayName(),
            environment: 'production',
            apiBaseUrl: $sysUrl,
            apiBearerToken: (string) ($peerStore->resolvePairedBearerToken($targetTier) ?? ''),
            isActive: true,
            useInterTierSignatureAuth: true,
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
            if ($sessionLevel !== null) {
                return self::LEVEL_PREFIX_MAP[$sessionLevel]
                    ?? AppTier::tryFromProfile($sessionLevel)?->prefix()
                    ?? $this->tablePrefix;
            }

            return $this->tablePrefix;
        }

        return self::LEVEL_PREFIX_MAP[$normalized]
            ?? AppTier::tryFromProfile($normalized)?->prefix()
            ?? self::LEVEL_PREFIX_MAP[self::DEFAULT_LEVEL];
    }

    /** {@inheritdoc} */
    public function resolveTableName(ModuleMetadata $module, string $level): string
    {
        if (!$module->isPanelManaged() && !$this->isLevelScopedModule($module->name)) {
            return $module->tableName;
        }

        $targetPrefix = $this->resolvePrefix($level);

        return $this->prefixBaseTable($module->tableName, $targetPrefix);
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
                    $field->relationTable,
                    $targetPrefix,
                    $targetUserTable
                );
                if ($mappedTable !== null) {
                    $adaptedExpr = str_replace(
                        ['p_rel_users_structure', 'p_mod_structure_records'],
                        [$targetPrefix . 'rel_users_structure', $targetPrefix . 'mod_structure_records'],
                        $field->columnExpression
                    );
                    $adapted[] = $field->withRelationTable($mappedTable, $adaptedExpr);
                    continue;
                }
            }
            $adapted[] = $field;
        }

        return $adapted;
    }

    /** {@inheritdoc} */
    public function getAvailableLevels(): array
    {
        if ($this->pdo !== null) {
            try {
                $picklistTable = $this->tablePrefix . 'core_picklist_records';
                $valuesTable = $this->tablePrefix . 'core_picklist_value_records';
                $stmt = $this->pdo->prepare(
                    'SELECT v.`value`, v.`label`, v.`color`, v.`icon_class` AS `icon` '
                    . "FROM `{$picklistTable}` p "
                    . "JOIN `{$valuesTable}` v ON v.`picklist_id` = p.`id` "
                    . 'WHERE p.`name` = :name AND v.`is_active` = 1 AND v.`is_pending_delete` = 0 '
                    . 'ORDER BY v.`sort_order` ASC'
                );
                if ($stmt instanceof \PDOStatement) {
                    $stmt->execute([':name' => 'system_level']);
                    /** @var list<array{value: string, label: string, color: ?string, icon: ?string}> $rows */
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if ($rows !== []) {
                        return $rows;
                    }
                }
            } catch (\Exception $e) {
                error_log($e->getMessage());
            }
        }

        return [
            ['value' => 'panel', 'label' => 'Panel', 'color' => '#0d6efd', 'icon' => 'bi bi-shield-lock'],
            ['value' => 'helpdesk', 'label' => 'Helpdesk', 'color' => '#fd7e14', 'icon' => 'bi bi-headset'],
            ['value' => 'crm', 'label' => 'CRM', 'color' => '#198754', 'icon' => 'bi bi-building'],
            ['value' => 'shop', 'label' => 'Shop', 'color' => '#6f42c1', 'icon' => 'bi bi-cart3'],
        ];
    }

    private function prefixBaseTable(string $baseName, string $targetPrefix): string
    {
        if (preg_match('/^[a-z]_/', $baseName) === 1) {
            return $targetPrefix . substr($baseName, 2);
        }

        return $baseName;
    }

    private function resolveAdaptedRelationTable(
        string $relationTable,
        string $targetPrefix,
        string $targetUserTable
    ): ?string {
        if (str_ends_with($relationTable, 'users_records')) {
            return $targetUserTable;
        }

        $scopedSuffixes = [
            'core_module_records', 'core_section_records', 'core_uitype_records',
            'core_layout_widgets', 'core_menu_records', 'core_view_template_records',
            'core_widget_records', 'core_relation_grid_records', 'core_grid_tab_records',
            'mod_categories_records', 'mod_structure_records', 'mod_profiles_records',
            'mod_access_records', 'mod_cron_records', 'mod_user_sessions',
            'mod_integrations_records', 'mod_ai_threads_records', 'mod_ai_proposals_records',
            'logs_user_auth_records', 'logs_audit_guest_records', 'logs_audit_create_records',
            'logs_audit_read_records', 'logs_audit_update_records', 'logs_audit_delete_records',
            'logs_audit_actions_records', 'logs_api_requests_records', 'logs_ai_chat_records',
        ];
        foreach ($scopedSuffixes as $s) {
            if (str_ends_with($relationTable, $s)) {
                return $targetPrefix . $s;
            }
        }

        return null;
    }
}
