<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PolymorphicRelationManager;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Resolves tier-aware communication channel availability, quick-create prefill mappings,
 * and dynamic column presence flags (`has_communication_axis`, `has_relation_blocks`) for Record 360°.
 */
final class Record360CommunicationCapabilityResolver implements ResettableCacheInterface
{
    public const array CALENDAR_PREFILL_MAP = [
        'companies' => 'related_party_ref', 'partners' => 'related_party_ref', 'suppliers' => 'related_party_ref',
        'contacts' => 'contact_ref',
        'opportunities' => 'process_ref', 'contracts' => 'process_ref',
        'projects' => 'process_ref', 'campaigns' => 'process_ref',
        'tickets' => 'subprocess_ref', 'quotes' => 'subprocess_ref', 'orders' => 'subprocess_ref',
        'invoices' => 'subprocess_ref', 'cost_invoices' => 'subprocess_ref', 'proforma_invoices' => 'subprocess_ref',
        'invoice_payments' => 'subprocess_ref', 'inquiries' => 'subprocess_ref', 'carts' => 'subprocess_ref',
        'project_stages' => 'subprocess_ref', 'project_tasks' => 'subprocess_ref',
    ];

    private const array LOG_MODULES = [
        'ksef_sync_logs', 'logs_ai_chat', 'logs_api', 'logs_audit_actions', 'logs_audit_create',
        'logs_audit_delete', 'logs_audit_guest', 'logs_audit_read', 'logs_audit_update',
        'logs_auth', 'logs_cron', 'logs_sessions', 'mail_reputation_events', 'sync_monitor', 'user_password_resets',
    ];

    private const array STANDALONE_NO_RELATION_MODULES = [
        'account_lockouts', 'automation_cron', 'automation_queue', 'cron', 'data_mapping',
        'mail_queue', 'mail_servers', 'mail_smtp', 'newsletter', 'notifications',
        'process_targets', 'reviews', 'sso_providers',
    ];

    private const array LINE_ITEMS_MODULES = [
        'carts', 'cost_invoices', 'invoices', 'orders', 'proforma_invoices', 'quotes',
    ];

    private readonly RecordSectionBlockRegistry $blockRegistry;
    private readonly Relation360CatalogLoader $catalog;

    public function __construct(
        ?RecordSectionBlockRegistry $blockRegistry = null,
        ?Relation360CatalogLoader $catalog = null,
    ) {
        $this->catalog = $catalog ?? new Relation360CatalogLoader();
        $this->blockRegistry = $blockRegistry ?? new RecordSectionBlockRegistry($this->catalog);
    }

    public static function resetMemoryState(): void
    {
        Relation360CatalogLoader::resetMemoryState();
    }

    /**
     * @param array<string, mixed> $safeRecord
     * @param array<string, mixed> $viewConfig
     * @return array<string, mixed>
     */
    public function resolve(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        array $safeRecord,
        PermissionContext $context,
        PermissionGuard $guard,
        array $viewConfig = [],
    ): array {
        $mod = strtolower(trim($moduleName));
        $safePrefix = TierRegistry::isValidPrefix(trim($prefix)) ? trim($prefix) : AppTier::workspace()->prefix();
        if ($pdo === null || $mod === '' || !$context->isAuthenticated()) {
            return $this->emptyCapabilities($mod);
        }

        $probeDatabase = (bool) ($viewConfig['_probe_db'] ?? true);
        [$catalogExists, $activeModules] = $probeDatabase
            ? $this->loadActiveTierModules($pdo, $safePrefix)
            : [false, []];
        $modMeta = $activeModules[$mod] ?? null;
        $defaultType = (str_starts_with($mod, 'logs_') || in_array($mod, self::LOG_MODULES, true)) ? 'log' : 'crud';
        $modType = strtolower(trim((string) ($modMeta['type'] ?? $defaultType)));
        $hasLineItems = ((int) ($modMeta['has_line_items'] ?? 0) === 1)
            || in_array($mod, self::LINE_ITEMS_MODULES, true)
            || ModuleMetadata::matchesBootstrapCapability($mod, 'line_items');
        $rawPhone = $safeRecord['phone']
            ?? $safeRecord['mobile']
            ?? $safeRecord['work_phone']
            ?? $safeRecord['secondary_phone']
            ?? '';

        $scope = [
            'prefix'         => $safePrefix,
            'mod'            => $mod,
            'mod_type'       => $modType,
            'catalog_exists' => $catalogExists,
            'active_modules' => $activeModules,
            'email'          => trim((string) ($safeRecord['email'] ?? $safeRecord['work_email'] ?? '')),
            'phone'          => trim((string) $rawPhone),
        ];
        $channels = $this->resolveChannels($pdo, $scope, $context, $guard);
        $webmailOk = $this->isWebmailComposeActive($scope, $context, $guard);
        $actions = $this->buildTimelineActions(
            $scope, (int) ($safeRecord['id'] ?? 0), $channels, $webmailOk, $context, $guard
        );
        $hidden = is_array($viewConfig['hidden_blocks'] ?? null) ? $viewConfig['hidden_blocks'] : [];

        return [
            'module_type'            => $modType,
            'has_line_items'          => $hasLineItems,
            'has_communication_axis' => $this->computeHasCommunicationAxis($channels, $hidden),
            'has_relation_blocks'    => $this->computeHasRelationBlocks(
                $pdo, $scope, $channels['calendar'], $viewConfig, $context, $guard
            ),
            'channels'               => $channels,
            'actions'                => $actions,
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @return array{comment: bool, calendar: bool, email: bool, document: bool, phone: bool, audit: bool}
     */
    private function resolveChannels(PDO $pdo, array $scope, PermissionContext $ctx, PermissionGuard $guard): array
    {
        if ($scope['mod_type'] === 'log') {
            return [
                'comment' => false, 'calendar' => false, 'email' => false,
                'document' => false, 'phone' => false, 'audit' => false,
            ];
        }

        $prefix = (string) $scope['prefix'];
        $tier = AppTier::tryFromPrefix($prefix);
        $mod = (string) $scope['mod'];
        $catOk = (bool) $scope['catalog_exists'];
        /** @var array<string, array<string, mixed>> $active */
        $active = $scope['active_modules'];
        $allow = static fn(string $slug): bool => $tier !== null && TierAccessPolicy::allowsModule($tier, $slug);

        $calendarOk = $this->isLinkedChannelActive($pdo, $scope, 'calendar', $allow('calendar'), $ctx, $guard);
        $documentOk = $this->isLinkedChannelActive($pdo, $scope, 'documents', $allow('documents'), $ctx, $guard);
        $commentModOk = $catOk ? isset($active['comments']) : $allow('comments');
        $commentOk = $mod !== 'comments' && $commentModOk && $guard->canView($ctx, 'module', 'comments');
        $emailFallback = $allow('emails') || $allow('webmail');
        $emailOk = $this->resolveEmailChannel($pdo, $scope, $emailFallback, $ctx, $guard);
        $phoneOk = $this->resolvePhoneChannel((string) $scope['phone'], $mod, $calendarOk, $ctx, $guard);
        $auditTbl = $prefix . 'logs_audit_update_records';
        $auditOk = (!$catOk || SqlTableSchemaHelper::tableExists($pdo, $auditTbl))
            && $guard->canView($ctx, 'module', 'logs_audit_update');

        return [
            'comment' => $commentOk, 'calendar' => $calendarOk, 'email' => $emailOk,
            'document' => $documentOk, 'phone' => $phoneOk, 'audit' => $auditOk,
        ];
    }

    /** @param array<string, mixed> $scope */
    private function isLinkedChannelActive(
        PDO $pdo, array $scope, string $channelMod, bool $fallbackInstalled,
        PermissionContext $ctx, PermissionGuard $guard,
    ): bool {
        $mod = (string) $scope['mod'];
        $catOk = (bool) $scope['catalog_exists'];
        /** @var array<string, array<string, mixed>> $active */
        $active = $scope['active_modules'];
        $installed = $catOk ? isset($active[$channelMod]) : $fallbackInstalled;
        if ($mod === $channelMod || !$installed || !$guard->canView($ctx, 'module', $channelMod)) {
            return false;
        }

        return isset(self::CALENDAR_PREFILL_MAP[$mod])
            || $this->hasPolymorphicLink($pdo, (string) $scope['prefix'], $mod, $channelMod, $catOk);
    }

    /** @param array<string, mixed> $scope */
    private function resolveEmailChannel(
        PDO $pdo, array $scope, bool $isCrmFallback, PermissionContext $ctx, PermissionGuard $guard,
    ): bool {
        $mod = (string) $scope['mod'];
        if ($mod === 'emails') {
            return false;
        }
        $catOk = (bool) $scope['catalog_exists'];
        /** @var array<string, array<string, mixed>> $active */
        $active = $scope['active_modules'];
        $installed = $catOk ? (isset($active['emails']) || isset($active['webmail'])) : $isCrmFallback;
        $canView = $guard->canView($ctx, 'module', 'emails') || $guard->canView($ctx, 'module', 'webmail');
        if (!$installed || !$canView) {
            return false;
        }

        return ((string) $scope['email']) !== ''
            || isset(self::CALENDAR_PREFILL_MAP[$mod])
            || $this->hasPolymorphicLink($pdo, (string) $scope['prefix'], $mod, 'emails', $catOk);
    }

    private function resolvePhoneChannel(
        string $phone, string $mod, bool $calendarOk, PermissionContext $ctx, PermissionGuard $guard,
    ): bool {
        if ($phone !== '') {
            return true;
        }

        return $calendarOk && (
            $guard->canField($ctx, $mod, 'phone', 'read')
            || $guard->canField($ctx, $mod, 'mobile', 'read')
            || $guard->canField($ctx, $mod, 'work_phone', 'read')
            || $guard->canField($ctx, $mod, 'secondary_phone', 'read')
        );
    }

    private function hasPolymorphicLink(
        PDO $pdo, string $prefix, string $targetMod, string $sourceMod, bool $catalogExists,
    ): bool {
        if (!$catalogExists) {
            return false;
        }

        return (new PolymorphicRelationManager($prefix))
            ->discoverPolymorphicSourcesTargeting($pdo, $targetMod, [$sourceMod], $prefix) !== [];
    }

    /**
     * @param array{comment: bool, calendar: bool, email: bool, document: bool, phone: bool, audit: bool} $channels
     * @param list<mixed>                                                                                  $hidden
     */
    private function computeHasCommunicationAxis(array $channels, array $hidden): bool
    {
        $hasTimelineSource = $channels['comment'] || $channels['calendar']
            || $channels['email'] || $channels['document'] || $channels['audit'];
        $timelineVisible = !in_array('system:timeline_360', $hidden, true);
        $stripVisible = !in_array('system:kpi_strip', $hidden, true)
            && ($channels['comment'] || $channels['calendar'] || $channels['email'] || $channels['phone']);

        return ($hasTimelineSource && $timelineVisible) || $stripVisible;
    }

    /**
     * @param array<string, mixed> $scope
     * @param array<string, mixed> $viewConfig
     */
    private function computeHasRelationBlocks(
        PDO $pdo, array $scope, bool $supportsCalendar, array $viewConfig,
        PermissionContext $ctx, PermissionGuard $guard,
    ): bool {
        $mod = (string) $scope['mod'];
        $hidden = is_array($viewConfig['hidden_blocks'] ?? null) ? $viewConfig['hidden_blocks'] : [];
        if ($scope['mod_type'] === 'log') {
            return false;
        }
        unset($supportsCalendar, $hidden);

        return !$scope['catalog_exists']
            ? !in_array($mod, self::STANDALONE_NO_RELATION_MODULES, true)
            : array_any(
                $this->blockRegistry->discoverAuthorizedBlocks(
                    $pdo, (string) $scope['prefix'], $mod, $ctx, $guard, $viewConfig
                ),
                static fn(object $b): bool => $b->category === 'relation' && $b->isVisible
            );
    }

    /** @param array<string, mixed> $scope */
    private function isWebmailComposeActive(array $scope, PermissionContext $ctx, PermissionGuard $guard): bool
    {
        if ($scope['mod_type'] === 'log' || (string) $scope['mod'] === 'emails') {
            return false;
        }
        $tier = AppTier::tryFromPrefix((string) $scope['prefix']);
        $tierAllowsWebmail = $tier !== null && TierAccessPolicy::allowsModule($tier, 'webmail');
        /** @var array<string, array<string, mixed>> $active */
        $active = $scope['active_modules'];
        $installed = (bool) $scope['catalog_exists']
            ? (isset($active['webmail']) || (isset($active['emails']) && $tierAllowsWebmail))
            : $tierAllowsWebmail;

        return $installed && $guard->canView($ctx, 'module', 'webmail');
    }

    /**
     * @param array<string, mixed>                                                                         $scope
     * @param array{comment: bool, calendar: bool, email: bool, document: bool, phone: bool, audit: bool} $channels
     * @return array<string, mixed>
     */
    private function buildTimelineActions(
        array $scope, int $recordId, array $channels, bool $webmailOk,
        PermissionContext $ctx, PermissionGuard $guard,
    ): array {
        $mod = (string) $scope['mod'];
        $email = (string) $scope['email'];
        $phone = (string) $scope['phone'];
        $prefill = self::CALENDAR_PREFILL_MAP[$mod] ?? 'related_party_ref';
        $canSendMail = $channels['email'] && $webmailOk;

        return [
            'can_comment'            => $channels['comment'] && $guard->canAction($ctx, 'create', 'comments'),
            'can_schedule'           => $channels['calendar'] && $guard->canAction($ctx, 'create', 'calendar'),
            'can_add_document'       => $channels['document'] && $guard->canAction($ctx, 'create', 'documents'),
            'schedule_prefill_field' => $prefill,
            'schedule_prefill_value' => $recordId > 0 ? ($mod . ':' . $recordId) : '',
            'document_prefill_field' => $prefill === 'contact_ref' ? 'related_party_ref' : $prefill,
            'can_send_email'         => $canSendMail,
            'recipient_email'        => $email,
            'recipient_phone'        => $phone,
        ];
    }

    /** @return array{0: bool, 1: array<string, array<string, mixed>>} */
    private function loadActiveTierModules(PDO $pdo, string $prefix): array
    {
        if (SqlTableSchemaHelper::getTableColumns($pdo, $prefix . 'core_module_records') === []) {
            return [false, []];
        }

        return [true, $this->catalog->findActiveModulesByName($pdo, $prefix)];
    }

    /** @return array<string, mixed> */
    public function emptyCapabilities(string $moduleName = ''): array
    {
        $mod = strtolower(trim($moduleName));

        return [
            'module_type'            => 'crud',
            'has_line_items'          => ModuleMetadata::matchesBootstrapCapability($mod, 'line_items'),
            'has_communication_axis' => false,
            'has_relation_blocks'    => false,
            'channels'               => [
                'comment' => false, 'calendar' => false, 'email' => false,
                'document' => false, 'phone' => false, 'audit' => false,
            ],
            'actions'                => [
                'can_comment'            => false,
                'can_schedule'           => false,
                'can_add_document'       => false,
                'schedule_prefill_field' => self::CALENDAR_PREFILL_MAP[$mod] ?? 'related_party_ref',
                'schedule_prefill_value' => '',
                'document_prefill_field' => 'related_party_ref',
                'can_send_email'         => false,
                'recipient_email'        => '',
                'recipient_phone'        => '',
            ],
        ];
    }
}
