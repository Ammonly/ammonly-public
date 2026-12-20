<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGateway;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Instance\Domain\Model\UserInstance;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Enforces authenticated tier boundaries and CBAC module permissions before remote or cross-tier Engine gateway calls.
 */
final readonly class RemoteCrudAccessGuard
{
    public static function guardModuleAndLevel(
        UniversalCrudService $crudService,
        string $moduleNameOrId,
        ?string $rawLevel,
        PermissionContext $context
    ): ?string {
        $resolvedModuleName = $moduleNameOrId;
        if (ctype_digit($moduleNameOrId)) {
            $resolvedModule = $crudService->getMetadataRepository()->findModuleById((int) $moduleNameOrId);
            $resolvedModuleName = $resolvedModule->name;
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($resolvedModuleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($rawLevel, $context);

        return self::normalizeEffectiveModuleLevel($resolvedModuleName, $rawLevel, $safeLevel);
    }

    public static function normalizeEffectiveModuleLevel(
        string $moduleName,
        ?string $rawLevel,
        ?string $safeLevel,
        ?AppTier $activeTier = null
    ): ?string {
        if (SqlModuleCatalogReader::isControlPlaneOnlyModule($moduleName)) {
            return AppTier::panel()->value;
        }
        if (
            ($rawLevel === null || trim($rawLevel) === '')
            && BootstrapModuleCatalogConfig::hasCapability($moduleName, 'menu_navigation')
        ) {
            $resolvedTier = $activeTier ?? (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolveTier();

            return !$resolvedTier->isControlPlane()
                ? $resolvedTier->value
                : (SystemLevelResolver::resolveSessionLevel() ?? AppTier::panel()->value);
        }

        return $safeLevel;
    }

    public static function authorizeOperation(
        UniversalCrudService $crudService,
        string $moduleNameOrId,
        PermissionContext $context,
        string $operation
    ): void {
        if (!$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($moduleNameOrId);
        }

        $guard = $crudService->getGuard();
        $meta = $crudService->getMetadataRepository();

        try {
            $module = ctype_digit($moduleNameOrId)
                ? $meta->findModuleById((int) $moduleNameOrId)
                : $meta->findModule($moduleNameOrId);

            if ($operation === 'read') {
                $guard->assertReadAccess($module, $context);
                return;
            }
            if ($operation === 'delete') {
                $guard->assertDeleteAccess($module, $context);
                return;
            }
            $writeAction = $operation === 'create' ? 'create' : 'update';
            $guard->assertWriteAccess($module, $context, null, [], 'user', $writeAction);
        } catch (ModuleNotFoundException) {
            $actionKey = $operation === 'update' ? 'edit' : $operation;
            $allowed = $operation === 'read'
                ? $guard->canView($context, 'module', $moduleNameOrId)
                : $guard->canAction($context, $actionKey, $moduleNameOrId);
            if (!$allowed) {
                throw PermissionDeniedException::superuserRequired($moduleNameOrId);
            }
        }
    }

    public static function resolveRemoteInstance(
        ?InstanceContextManagerInterface $instanceContextManager,
        ?RemoteInstanceEngineGatewayInterface $remoteGateway,
        ?string $level = null,
        bool $requireExplicitGatewayForManager = true
    ): ?UserInstance {
        if ($instanceContextManager?->isRemote()) {
            $active = $instanceContextManager->getActiveInstance();
            if ($active !== null && (!$requireExplicitGatewayForManager || $remoteGateway !== null)) {
                return $active;
            }
        }

        return SystemLevelResolver::resolveCrossTierInstance($level);
    }

    public static function resolveGateway(
        ?RemoteInstanceEngineGatewayInterface $remoteGateway,
        ?PermissionContext $actorContext = null,
    ): RemoteInstanceEngineGatewayInterface {
        $gateway = $remoteGateway
            ?? new RemoteInstanceEngineGateway(
                new \App\Core\Engine\Infrastructure\Client\ClusterTierEngineApiClientAdapter(
                    actorContext: $actorContext
                )
            );

        return ($gateway instanceof RemoteInstanceEngineGateway && $actorContext !== null)
            ? $gateway->withActorContext($actorContext)
            : $gateway;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function filterRemoteReadData(
        UniversalCrudService $crudService,
        string $moduleNameOrId,
        PermissionContext $context,
        array $data,
    ): array {
        [$moduleName, $declaredFields] = self::resolveKnownModuleAndFieldSet($crudService, $moduleNameOrId);
        if ($moduleName === null) {
            return $data;
        }
        $guard = $crudService->getGuard();
        if (isset($data['records']) && is_array($data['records'])) {
            $data['records'] = array_values(array_map(
                static fn(mixed $row): mixed => is_array($row)
                    ? self::projectReadableRow($guard, $context, $moduleName, $row, $declaredFields)
                    : $row,
                $data['records']
            ));
        }
        if (isset($data['record']) && is_array($data['record'])) {
            $data['record'] = self::projectReadableRow($guard, $context, $moduleName, $data['record'], $declaredFields);
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function filterRemoteWriteInput(
        UniversalCrudService $crudService,
        string $moduleNameOrId,
        PermissionContext $context,
        array $input,
    ): array {
        [$moduleName] = self::resolveKnownModuleAndFieldSet($crudService, $moduleNameOrId);
        if ($moduleName === null) {
            return $input;
        }
        $guard = $crudService->getGuard();
        foreach (array_keys($input) as $fieldKey) {
            $key = (string) $fieldKey;
            if ($key !== '_level' && $key !== 'id' && !$guard->canField($context, $moduleName, $key, 'write')) {
                throw new PermissionDeniedException(sprintf(
                    'Field [%s] is not writable in module [%s] for the active profile.',
                    $key,
                    $moduleName
                ));
            }
        }

        return $input;
    }

    /**
     * @return array{0: ?string, 1: array<string, bool>}
     */
    private static function resolveKnownModuleAndFieldSet(
        UniversalCrudService $crudService,
        string $moduleNameOrId,
    ): array {
        $meta = $crudService->getMetadataRepository();
        try {
            $mod = ctype_digit($moduleNameOrId)
                ? $meta->findModuleById((int) $moduleNameOrId)
                : $meta->findModule($moduleNameOrId);
            $declared = [];
            foreach ($meta->findFields($mod->id) as $field) {
                $declared[strtolower($field->fieldKey)] = true;
            }

            return [$mod->name, $declared];
        } catch (ModuleNotFoundException) {
            return [null, []];
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, bool>  $declaredFields
     * @return array<string, mixed>
     */
    private static function projectReadableRow(
        \App\Core\Engine\Application\Security\PermissionGuard $guard,
        PermissionContext $context,
        string $moduleName,
        array $row,
        array $declaredFields = [],
    ): array {
        $rowLowerMap = [];
        foreach (array_keys($row) as $rk) {
            $rowLowerMap[strtolower((string) $rk)] = (string) $rk;
        }

        $projected = [];
        foreach ($row as $key => $val) {
            $fieldKey = (string) $key;
            $lower = strtolower($fieldKey);
            if (
                !ApiFieldProjectionGuard::isPermanentlySecretKey($lower)
                && self::isReadableRemoteFieldOrCompanion(
                    $guard,
                    $context,
                    $moduleName,
                    $fieldKey,
                    $declaredFields,
                    $rowLowerMap
                )
            ) {
                $projected[$fieldKey] = $val;
            }
        }

        return $projected;
    }

    /**
     * @param array<string, bool>   $declaredFields
     * @param array<string, string> $rowLowerMap
     */
    private static function isReadableRemoteFieldOrCompanion(
        \App\Core\Engine\Application\Security\PermissionGuard $guard,
        PermissionContext $context,
        string $moduleName,
        string $fieldKey,
        array $declaredFields,
        array $rowLowerMap,
    ): bool {
        $lower = strtolower($fieldKey);
        if ($lower === 'id' || in_array($lower, ApiFieldProjectionGuard::STRUCTURAL_READ_KEYS, true)) {
            return $lower === 'id' || $guard->canField($context, $moduleName, $fieldKey, 'read');
        }
        if ($declaredFields !== [] && isset($declaredFields[$lower])) {
            return $guard->canField($context, $moduleName, $fieldKey, 'read');
        }
        $companionBase = self::resolveCompanionBaseField($lower, $declaredFields, $rowLowerMap);
        $targetField = $companionBase ?? $fieldKey;

        return strtolower($targetField) === 'id' || $guard->canField($context, $moduleName, $targetField, 'read');
    }

    /**
     * @param array<string, bool>   $declaredFields
     * @param array<string, string> $rowLowerMap
     */
    private static function resolveCompanionBaseField(
        string $lower,
        array $declaredFields,
        array $rowLowerMap,
    ): ?string {
        $structural = ApiFieldProjectionGuard::STRUCTURAL_READ_KEYS;
        foreach (ApiFieldProjectionGuard::COMPANION_SUFFIXES as $suffix) {
            if (!str_ends_with($lower, $suffix)) {
                continue;
            }
            $baseLower = substr($lower, 0, -strlen($suffix));
            if ($baseLower === '' || ApiFieldProjectionGuard::isPermanentlySecretKey($baseLower)) {
                continue;
            }
            $isKnownBase = $declaredFields !== []
                ? (isset($declaredFields[$baseLower]) || in_array($baseLower, $structural, true))
                : (isset($rowLowerMap[$baseLower]) || in_array($baseLower, $structural, true));
            if ($isKnownBase) {
                return $rowLowerMap[$baseLower] ?? $baseLower;
            }
        }

        return null;
    }

    public static function isEngineCreateAllowed(
        UniversalCrudService $crudService,
        string $module,
        ?string $level,
        PermissionContext $ctx,
        bool $isRemote
    ): bool {
        if (!$ctx->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($module);
        }
        $meta = $crudService->getMetadataRepository();
        try {
            $lookup = SystemLevelResolver::resolveModuleLookupName($module, $level, $meta);
            $resolved = ctype_digit($lookup) ? $meta->findModuleById((int) $lookup) : $meta->findModule($lookup);
            $crudService->getGuard()->assertWriteAccess($resolved, $ctx, null, [], 'user', 'create');

            return $resolved->supportsEngineCreate();
        } catch (ModuleNotFoundException $e) {
            if (!$isRemote) {
                throw $e;
            }

            return (new \App\Core\Engine\Domain\Model\ModuleMetadata(
                0, 'crud', $module, $module, '', '', '', '1.0.0', true, '', '', '', 'id'
            ))->supportsEngineCreate();
        }
    }
}
