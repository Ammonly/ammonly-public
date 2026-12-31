<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Factory\AiCopilotApiFactory;
use App\Core\Api\Factory\ApiControlPlaneServiceFactory;
use App\Core\Api\Factory\LogisticsApiFactory;
use App\Core\Api\Factory\McpApiFactory;
use App\Core\Api\Factory\TinyAsrApiFactory;
use App\Core\Api\Presentation\Group\CommerceApiRouteGroup;
use App\Core\Api\Presentation\Group\ControlPlaneSystemApiRouteGroup;
use App\Core\Api\Presentation\Group\EngineApiRouteGroup;
use App\Core\Api\Presentation\Group\InvoicesApiRouteGroup;
use App\Core\Api\Presentation\Group\LogisticsApiRouteGroup;
use App\Core\Api\Presentation\Group\SystemApiRouteGroup;
use App\Core\Api\Presentation\Group\SystemUpdatesApiRouteGroup;
use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemUpdatesApiController;
use App\Core\Api\Factory\BrowserExtensionApiFactory;
use Psr\Http\Message\ResponseFactoryInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Assembles domain route groups for ApiDispatcher while keeping Presentation completely
 * isolated from PDO and SQL repositories (delegated to ApiControlPlaneServiceFactory).
 *
 * @package App\Core\Api\Presentation\Support
 */
final readonly class ApiDispatcherGroupAssembler
{
    /**
     * @param array<string, mixed> $deps
     * @return array{
     *     engine: EngineApiRouteGroup,
     *     commerce: CommerceApiRouteGroup,
     *     invoices: InvoicesApiRouteGroup,
     *     logistics: LogisticsApiRouteGroup,
     *     system: SystemApiRouteGroup,
     *     control_plane: ControlPlaneSystemApiRouteGroup
     * }
     */
    public static function assemble(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        array $deps,
    ): array {
        $guard = ($deps['permissionGuard'] ?? null) instanceof PermissionGuard
            ? $deps['permissionGuard']
            : ApiControlPlaneServiceFactory::resolvePermissionGuard($engineApi);
        $domainActionApi = $deps['domainActionApi']
            ?? ApiControlPlaneServiceFactory::createDomainActionApi($engineApi, $factory, $guard);
        $sudoMw = ($deps['sudoMiddleware'] ?? null) instanceof SudoModeMiddleware ? $deps['sudoMiddleware'] : null;
        $updatesApi = ($deps['systemUpdatesApi'] ?? null) instanceof SystemUpdatesApiController
            ? $deps['systemUpdatesApi']
            : ApiControlPlaneServiceFactory::createSystemUpdatesApi($engineApi, $factory, $guard, $sudoMw);

        return [
            'engine' => new EngineApiRouteGroup(
                engineApi:               $engineApi,
                gridWidgetApi:           $deps['gridWidgetApi'] ?? null,
                picklistValuesApi:       $deps['picklistValuesApi'] ?? null,
                factory:                 $factory,
                ownershipApi:            $deps['ownershipApi'] ?? null,
                mediaUploadApi:          $deps['mediaUploadApi'] ?? null,
                kanbanApi:               $deps['kanbanApi'] ?? null,
                ganttApi:                $deps['ganttApi'] ?? null,
                documentApi:             $deps['documentApi'] ?? null,
                inventoryFieldsApi:      $deps['inventoryFieldsApi'] ?? null,
                inventoryItemsApi:       $deps['inventoryItemsApi'] ?? null,
                languageTranslationsApi: $deps['languageTranslationsApi'] ?? null,
                dataExchangeApi:         $deps['dataExchangeApi'] ?? null,
                gridWidgetManagementApi: $deps['gridWidgetManagementApi'] ?? null,
                filterColumnsApi:        $deps['filterColumnsApi'] ?? null,
                domainActionApi:         $domainActionApi,
                permissionGuard:         $guard,
            ),
            'commerce' => new CommerceApiRouteGroup(
                $deps['taxRatesApi'] ?? null,
                $deps['taxGroupsApi'] ?? null,
                $deps['taxRulesApi'] ?? null,
                $deps['taxCalculateApi'] ?? null,
                $deps['discountsApi'] ?? null,
                $deps['currenciesApi'] ?? null,
                $deps['clientPricingApi'] ?? null,
                null,
                $guard,
                $factory,
                $deps['salesConversionApi'] ?? null
            ),
            'invoices' => new InvoicesApiRouteGroup(
                $deps['invoicesApi'] ?? null,
                $guard,
                $factory
            ),
            'logistics' => new LogisticsApiRouteGroup(
                $deps['logisticsApi'] ?? LogisticsApiFactory::createApiController($engineApi, $factory, $guard),
                $factory
            ),
            'system' => self::assembleSystemGroup($engineApi, $guard, $factory, $deps),
            'control_plane' => new ControlPlaneSystemApiRouteGroup(
                $factory,
                $deps['systemApiInspector'] ?? null,
                $deps['syncOutboxInboxApi']
                    ?? ApiControlPlaneServiceFactory::createSyncOutboxInboxApi($engineApi, $factory),
                $deps['auditRollbackApi']
                    ?? ApiControlPlaneServiceFactory::createAuditAndRollbackApi($engineApi, $factory, $guard),
                new SystemUpdatesApiRouteGroup(
                    $factory,
                    $updatesApi,
                    null,
                    ApiControlPlaneServiceFactory::createSystemOfflineModeApi($factory, $guard, $sudoMw)
                ),
                $guard,
                $deps['systemVaultApi']
                    ?? ApiControlPlaneServiceFactory::createSystemVaultApi($engineApi, $factory),
                $deps['tinyAsrSyncApi']
                    ?? TinyAsrApiFactory::createPackAndSyncController($factory, null, $engineApi)
            ),
        ];
    }

    /** @param array<string, mixed> $deps */
    private static function assembleSystemGroup(
        ?CentralEngineApiController $engineApi,
        ?PermissionGuard $guard,
        ResponseFactoryInterface $factory,
        array $deps,
    ): SystemApiRouteGroup {
        $sudoMw = ($deps['sudoMiddleware'] ?? null) instanceof SudoModeMiddleware ? $deps['sudoMiddleware'] : null;
        $rawSession = $deps['session'] ?? (
            ($deps['tokenMiddleware'] ?? null) instanceof ApiTokenMiddleware
                ? $deps['tokenMiddleware']->getSession()
                : null
        );
        $session = $rawSession instanceof SessionInterface ? $rawSession : null;

        $rawCurrentUser = $deps['currentUser'] ?? null;
        $currentUser = $rawCurrentUser instanceof \Yiisoft\User\CurrentUser ? $rawCurrentUser : null;
        $defaultTasksApi = ApiControlPlaneServiceFactory::createUserTasksApi($engineApi, $factory, $currentUser);
        $defaultNotifApi = ApiControlPlaneServiceFactory::createUserNotificationsApi(
            $engineApi,
            $factory,
            $currentUser
        );

        return new SystemApiRouteGroup(
            authApi: $deps['authApi'] ?? null,
            menuApi: $deps['menuApi'] ?? null,
            transApi: $deps['transApi'] ?? null,
            settingsApi: $deps['settingsApi'] ?? null,
            auditApi: $deps['auditApi'] ?? null,
            factory: $factory,
            aboutApi: $deps['aboutApi'] ?? null,
            aboutRequirementsApi: $deps['aboutRequirementsApi'] ?? null,
            layoutApi: $deps['layoutApi'] ?? null,
            cronApi: $deps['cronApi'] ?? null,
            mailApi: $deps['mailApi'] ?? null,
            instanceContextApi: $deps['instanceContextApi'] ?? null,
            adminTierContextApi: $deps['adminTierContextApi']
                ?? new \App\Core\Tier\Presentation\Api\AdminTierContextApiController($factory, session: $session),
            preferencesApi: $deps['preferencesApi'] ?? null,
            userProfileApi: $deps['userProfileApi'] ?? null,
            userTasksApi: $deps['userTasksApi'] ?? $defaultTasksApi,
            userNotificationsApi: $deps['userNotificationsApi'] ?? $defaultNotifApi,
            davDeviceApi: $deps['davDeviceApi'] ?? null,
            browserExtensionApi: $deps['browserExtensionApi']
                ?? BrowserExtensionApiFactory::createApiController($engineApi, $factory, $guard, $session),
            webmailApi: $deps['webmailApi'] ?? null,
            webmailEventsApi: $deps['webmailEventsApi'] ?? null,
            workflowApi: $deps['workflowApi'] ?? null,
            mfaApi: $deps['mfaApi'] ?? null,
            mapApi: $deps['mapApi'] ?? null,
            pdfApi: $deps['pdfApi'] ?? null,
            structureApi: $deps['structureApi'] ?? null,
            accessApi: $deps['accessApi'] ?? null,
            profileApi: $deps['profileApi'] ?? null,
            searchApi: $deps['searchApi'] ?? null,
            searchSettingsApi: $deps['searchSettingsApi'] ?? null,
            commentsApi: $deps['commentsApi'] ?? null,
            dashboardApi: $deps['dashboardApi'] ?? null,
            moduleBuilderApi: $deps['moduleBuilderApi'] ?? null,
            moduleViewDefaultsApi: $deps['moduleViewDefaultsApi']
                ?? ApiControlPlaneServiceFactory::createModuleViewDefaultsApi($engineApi, $factory, $guard),
            permissionGuard: $guard,
            accessDefinitionApi: $deps['accessDefinitionApi'] ?? null,
            webAuthnApi: $deps['webAuthnApi'] ?? null,
            ssoProviderAdminApi: $deps['ssoProviderAdminApi'] ?? null,
            sudoApi: $deps['sudoApi'] ?? null,
            serverInstancesApi: $deps['serverInstancesApi'] ?? null,
            clusterNodeApi: $deps['clusterNodeApi'] ?? null,
            sharingPolicyApi: $deps['sharingPolicyApi']
                ?? ApiControlPlaneServiceFactory::createSharingPolicyApi($engineApi, $factory, $guard),
            viewTemplateImportApi: $deps['viewTemplateImportApi']
                ?? ApiControlPlaneServiceFactory::createViewTemplateImportApi($engineApi, $factory, $guard, $sudoMw),
            mutationObserver: $deps['mutationObserver']
                ?? ApiControlPlaneServiceFactory::createMutationObserver($engineApi, $guard),
            aiCopilotApi: $deps['aiCopilotApi']
                ?? AiCopilotApiFactory::createApiController($engineApi, $factory, $guard, $session, $sudoMw),
            integrationsDiagnosticApi: $deps['integrationsDiagnosticApi']
                ?? ApiControlPlaneServiceFactory::createIntegrationsDiagnosticApi($engineApi, $factory, $guard),
            mcpApi: $deps['mcpApi']
                ?? McpApiFactory::createController($engineApi, $factory, $guard, $deps['searchApi'] ?? null),
            tinyAsrAdminApi: $deps['tinyAsrAdminApi']
                ?? TinyAsrApiFactory::createAdminController($engineApi, $factory, $guard),
        );
    }
}
