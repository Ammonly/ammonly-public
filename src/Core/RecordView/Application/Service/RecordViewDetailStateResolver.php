<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\RecordView\Application\DTO\RecordViewResolveQuery;
use App\Core\RecordView\Domain\Model\ResolvedRecordViewState;
use App\Core\RecordView\Infrastructure\Repository\SqlRecordViewRepository;
use App\Core\RecordWidget\Application\Service\RecordWidgetCanvasHydrator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Resolves single-record view state for detail views without exposing PDO or SQL repositories
 * inside Presentation Web controllers.
 *
 * @package App\Core\RecordView\Application\Service
 */
final readonly class RecordViewDetailStateResolver
{
    public function __construct(
        private ?PDO $pdo,
        private PermissionGuard $guard,
        private ?SessionInterface $session = null,
    ) {
    }

    public function resolve(RecordViewResolveQuery $query, ?string $defaultPrefix = null): ResolvedRecordViewState
    {
        $effectivePrefix = $this->resolveEffectivePrefix($query->level, $query->tablePrefix ?? $defaultPrefix);
        $repository = new SqlRecordViewRepository($this->pdo, $effectivePrefix);
        $preferenceService = new RecordViewPreferenceService($repository, $this->session);
        $orchestrator = new RecordViewOrchestrator(
            $repository,
            $preferenceService,
            $this->guard,
            null,
            null,
            $this->pdo,
            $effectivePrefix
        );

        $resolved = $orchestrator->resolve(new RecordViewResolveQuery(
            moduleName: $query->moduleName,
            recordId: $query->recordId,
            record: $query->record,
            sections: $query->sections,
            baseWidgetsConfig: $query->baseWidgetsConfig,
            context: $query->context,
            requestedViewSlug: $query->requestedViewSlug,
            tablePrefix: $effectivePrefix,
            level: $query->level,
        ));

        if ($resolved->isCustomWorkspace()) {
            return $resolved;
        }

        $hydrator = new RecordWidgetCanvasHydrator($this->pdo, $effectivePrefix, null, $this->guard);
        $tiles = $hydrator->hydrateTiles(
            $query->moduleName,
            $query->recordId,
            $query->record,
            $resolved->activeView->slug,
            $resolved->widgetsConfig,
            $query->context->actorUserId,
            $query->context
        );

        return $resolved->withCustomContext(['custom_record_widgets' => $tiles]);
    }

    private function resolveEffectivePrefix(?string $level, ?string $fallbackPrefix): string
    {
        $normalizedLevel = strtolower(trim((string) $level));
        $mapped = match ($normalizedLevel) {
            'panel'    => AppTier::panel()->prefix(),
            'helpdesk' => AppTier::helpdesk()->prefix(),
            'crm'      => AppTier::crm()->prefix(),
            'shop'     => AppTier::shop()->prefix(),
            default    => null,
        };
        if ($mapped !== null) {
            return $mapped;
        }
        $trimmed = trim((string) $fallbackPrefix);
        if (TierRegistry::isValidPrefix((string) ($trimmed))) {
            return $trimmed;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::panel()->prefix();
    }
}
