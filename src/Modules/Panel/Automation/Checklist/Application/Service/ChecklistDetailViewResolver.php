<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClientInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Checklist\Infrastructure\Repository\SqlChecklistRepository;
use Closure;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Resolves initial SSR Checklist state for detail views without introducing Presentation reverse imports
 * or direct SQL/PDO references inside UI Web controllers.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\Service
 */
final readonly class ChecklistDetailViewResolver
{
    private ?Closure $remoteInstanceResolver;

    public function __construct(
        private ?PDO $pdo,
        private PermissionGuard $guard,
        private ?RemoteInstanceApiClientInterface $remoteClient = null,
        ?callable $remoteInstanceResolver = null,
    ) {
        $this->remoteInstanceResolver = $remoteInstanceResolver !== null
            ? Closure::fromCallable($remoteInstanceResolver)
            : null;
    }

    /**
     * @param array<string, mixed>      $record
     * @param array<int, FieldMetadata> $fields
     * @return array<string, mixed>|null
     */
    public function resolve(
        string $moduleName,
        int $recordId,
        array $record,
        array $fields,
        PermissionContext $context,
        ?string $level = null
    ): ?array {
        if ($recordId <= 0
            || !$context->isAuthenticated()
            || !$this->guard->canView($context, 'module', $moduleName)
            || !$this->guard->canRecord($context, $record + ['module_name' => $moduleName], 'read')
        ) {
            return null;
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($level, $context);

        $remote = $this->tryResolveCrossTier($moduleName, $recordId, $record, $context, $safeLevel);
        if ($remote !== null || $this->pdo === null) {
            return $remote;
        }

        return $this->evaluateFromDatabase($this->pdo, $moduleName, $recordId, $record, $fields, $context, $safeLevel);
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    private function tryResolveCrossTier(
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        ?string $level
    ): ?array {
        $instance = $this->resolveCrossTierInstance($level);
        if (!$instance instanceof UserInstance) {
            return null;
        }
        $result = null;
        try {
            $base = $this->remoteClient ?? new RemoteInstanceApiClient();
            $client = $base instanceof RemoteInstanceApiClient ? $base->withActorContext($context) : $base;
            $res = $client->get($instance, sprintf('/engine/%s/%d/checklist', rawurlencode($moduleName), $recordId));
            $data = is_array($res['data'] ?? null) ? $res['data'] : $res;
            if (($data['has_checklist'] ?? false) === true) {
                $data['can_update_record'] = $this->guard->canAction($context, 'update', $moduleName)
                    && $this->guard->canRecord($context, array_merge($record, ['module' => $moduleName]), 'update');
                $result = $data;
            }
        } catch (RuntimeException) {
            $result = null;
        }

        return $result;
    }

    private function resolveCrossTierInstance(?string $level): ?UserInstance
    {
        if ($level === null || $level === '') {
            return null;
        }
        $resolved = $this->remoteInstanceResolver !== null
            ? ($this->remoteInstanceResolver)($level)
            : SystemLevelResolver::resolveCrossTierInstance($level);

        return $resolved instanceof UserInstance ? $resolved : null;
    }

    /**
     * @param array<string, mixed>      $record
     * @param array<int, FieldMetadata> $fields
     * @return array<string, mixed>|null
     */
    private function evaluateFromDatabase(
        PDO $pdo,
        string $moduleName,
        int $recordId,
        array $record,
        array $fields,
        PermissionContext $context,
        ?string $level
    ): ?array {
        try {
            $prefix = $level !== null ? AppTier::tryFromProfile($level)?->prefix() : null;
            $repo = new SqlChecklistRepository($pdo, $prefix);
            if (!$repo->hasActiveItemsForModule($moduleName, $prefix)) {
                return null;
            }

            $labels = [];
            foreach ($fields as $field) {
                $labels[$field->fieldKey] = $field->label;
            }
            $canUpdate = $this->guard->canAction($context, 'update', $moduleName)
                && $this->guard->canRecord($context, array_merge($record, ['module' => $moduleName]), 'update');

            return (new ChecklistEvaluatorService($repo, pdo: $pdo))
                ->evaluateRecord($moduleName, $recordId, $record, $labels, $canUpdate, $prefix);
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            $isIgnorable = $e->getCode() === '42S02'
                || str_contains($msg, 'no such table')
                || str_contains($msg, "doesn't exist")
                || str_contains($msg, 'command denied');
            if (!$isIgnorable) {
                throw $e;
            }

            return null;
        }
    }
}
