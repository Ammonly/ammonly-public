<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Application\Service\RecordSectionBlockRegistry;
use App\Core\RecordView\Application\Service\Relation360PortfolioHydrator;
use App\Core\RecordView\Domain\Contract\RecordViewProviderInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Custom Record View Workspace Provider (`record_360_workspace`) rendering a modern,
 * relation-driven 3-Column & 2-Column 360° summary view across CRM, Helpdesk, and Panel modules.
 */
final readonly class Record360WorkspaceViewProvider implements RecordViewProviderInterface
{
    public const string PROVIDER_KEY = 'record_360_workspace';

    private Relation360PortfolioHydrator $hydrator;
    private RecordSectionBlockRegistry $blockRegistry;

    public function __construct(
        private ?PDO $pdo = null,
        private ?PermissionGuard $guard = null,
        private ?string $defaultPrefix = null,
        ?Relation360PortfolioHydrator $hydrator = null,
        ?RecordSectionBlockRegistry $blockRegistry = null,
    ) {
        $this->hydrator = $hydrator ?? new Relation360PortfolioHydrator();
        $this->blockRegistry = $blockRegistry ?? new RecordSectionBlockRegistry();
    }

    public function getProviderKey(): string
    {
        return self::PROVIDER_KEY;
    }

    public function getTemplatePath(): string
    {
        return 'engine/record_360/workspace_360.twig';
    }

    /** {@inheritdoc} */
    public function getStylesheets(): array
    {
        return [
            '/assets/css/engine-record-360.css',
            '/assets/css/engine-record-360-timeline.css',
            '/assets/css/engine-record-360-relations.css',
        ];
    }

    /** {@inheritdoc} */
    public function getScripts(): array
    {
        return [
            '/assets/engine/record/record-360-timeline-actions.js',
            '/assets/engine/record/record-360-inline-composer.js',
            '/assets/engine/record/record-360-pagination.js',
            '/assets/engine/record/record-360-relation-modal.js',
            '/assets/engine/record/record-360-workspace.js',
        ];
    }

    /** {@inheritdoc} */
    public function buildViewContext(
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        ?string $level = null,
    ): array {
        $cfg = is_array($record['_record_view_config'] ?? null) ? $record['_record_view_config'] : [];
        if ($this->pdo === null || $this->guard === null || !$context->isAuthenticated()) {
            return [
                'workspace_360' => $this->hydrator->emptyWorkspace($moduleName, $recordId),
            ];
        }

        $prefix = $this->resolveActiveTierPrefix($context, $level);
        $hasOrchestratorSlug = is_string($record['_record_view_slug'] ?? null) && $record['_record_view_slug'] !== '';
        $viewSlug = $hasOrchestratorSlug ? $record['_record_view_slug'] : 'summary_360';
        $modDefaults = \App\Core\RecordView\Application\Service\ModuleViewDefaultsCacheService::getSurfaceDefaults(
            $this->pdo,
            $prefix,
            $moduleName,
            $viewSlug
        );
        $baseCfg = $modDefaults !== [] ? array_replace($cfg, $modDefaults) : $cfg;
        $userPrefs = $hasOrchestratorSlug
            ? $this->blockRegistry->readUserPreferences(
                $this->pdo,
                $prefix,
                $context->actorUserId,
                $moduleName,
                $viewSlug
            )
            : [];
        $effectiveCfg = $this->blockRegistry->resolveEffectiveConfig($baseCfg, $userPrefs);
        $hydrated = $this->hydrator->hydrateHeroShell(
            $this->pdo,
            $prefix,
            $moduleName,
            $recordId,
            array_merge($record, [
                '_record_view_config' => $effectiveCfg,
                '_record_view_slug'   => $viewSlug,
            ]),
            $context,
            $this->guard
        );
        $hydrated['has_user_override'] = $userPrefs !== [];

        return ['workspace_360' => $hydrated];
    }

    private function resolveActiveTierPrefix(PermissionContext $context, ?string $level): string
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier !== null && !$actorTier->isControlPlane()) {
            return $actorTier->prefix();
        }
        $cleanLevel = strtolower(trim((string) $level));
        $mapped = $cleanLevel !== '' ? AppTier::tryFromProfile($cleanLevel)?->prefix() : null;
        if ($mapped !== null) {
            return $mapped;
        }
        $candidate = ($this->defaultPrefix !== null && TierRegistry::isValidPrefix((string) ($this->defaultPrefix)))
            ? $this->defaultPrefix
            : trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($candidate)) ? $candidate : AppTier::workspace()->prefix();
    }
}
