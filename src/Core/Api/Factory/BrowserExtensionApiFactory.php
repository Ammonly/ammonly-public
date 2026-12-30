<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Security\AiOutputAndPromptSanitizer;
use App\Core\Assistant\Application\Service\AiFormPrefillResolverService;
use App\Core\Assistant\Application\Service\AiQuotaAndCircuitBreakerService;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Application\Service\AiSpeechTranscriptionService;
use App\Core\Assistant\Application\Service\AiVisionExtractionService;
use App\Core\Assistant\Application\Service\LlmGatewayService;
use App\Core\Assistant\Infrastructure\Llm\PinnedCurlJsonTransport;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Directory\BrowserExtension\Application\Service\BrowserExtensionAiEnricherService;
use App\Modules\Workspace\Directory\BrowserExtension\Application\Service\BrowserExtensionContactImportService;
use App\Modules\Workspace\Directory\BrowserExtension\Application\Service\BrowserExtensionPackageBuilderService;
use App\Modules\Workspace\Directory\BrowserExtension\Application\Service\BrowserExtensionSessionStateService;
use App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Repository\SqlBrowserExtensionCandidateLookup;
use App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Repository\SqlBrowserExtensionPairingRepository;
use App\Modules\Workspace\Directory\BrowserExtension\Infrastructure\Service\RuntimeBrowserExtensionFeaturePolicy;
use App\Modules\Workspace\Directory\BrowserExtension\Presentation\Api\BrowserExtensionAiApiController;
use App\Modules\Workspace\Directory\BrowserExtension\Presentation\Api\BrowserExtensionApiController;
use App\Modules\Workspace\Directory\BrowserExtension\Presentation\Api\BrowserExtensionSessionAuthorizer;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use ReflectionObject;
use Yiisoft\Session\SessionInterface;

/**
 * Composition root factory assembling `BrowserExtensionApiController` (with AI enrichment & Vision OCR)
 * across CRM (`c_`) and Helpdesk (`h_`) tiers outside Presentation route groups.
 *
 * @package App\Core\Api\Factory
 */
final readonly class BrowserExtensionApiFactory
{
    public static function createApiController(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        ?SessionInterface $session,
    ): ?BrowserExtensionApiController {
        if ($engineApi === null || $guard === null || $session === null || !self::hasCrudService($engineApi)) {
            return null;
        }

        try {
            $pdo = $engineApi->getPdo();
            $crudService = $engineApi->getCrudService();
            $tierContext = defined('AMMONLY_APP_PROFILE')
                ? (string) AMMONLY_APP_PROFILE
                : (string) ($_SERVER['REQUEST_URI'] ?? '');
            $activeTier = $tierContext !== ''
                ? (AppTier::tryFromProfile($tierContext) ?? AppTier::fromPath($tierContext))
                : (new TierPrefixResolver(pdo: $pdo))->resolveTier();
            $prefix = $activeTier->prefix();
            $pairingRepo = new SqlBrowserExtensionPairingRepository($pdo, null, $prefix);
            $candidateLookup = new SqlBrowserExtensionCandidateLookup($pdo, $prefix);
            $importService = new BrowserExtensionContactImportService($crudService, $guard, $candidateLookup);
            $featurePolicy = new RuntimeBrowserExtensionFeaturePolicy($pdo, $prefix);
            $aiController = self::buildAiApiController(
                $engineApi,
                $guard,
                $session,
                $factory,
                $featurePolicy,
                $pairingRepo,
                $importService
            );

            return new BrowserExtensionApiController(
                pairingRepository: $pairingRepo,
                importService: $importService,
                packageBuilder: new BrowserExtensionPackageBuilderService(),
                sessionState: new BrowserExtensionSessionStateService($session),
                featurePolicy: $featurePolicy,
                permissionGuard: $guard,
                session: $session,
                factory: $factory,
                aiController: $aiController,
            );
        } catch (Exception $e) {
            error_log('[BrowserExtensionApiFactory] Failed closed during wiring: ' . $e->getMessage());

            return null;
        }
    }

    private static function buildAiApiController(
        CentralEngineApiController $engineApi,
        PermissionGuard $guard,
        SessionInterface $session,
        ResponseFactoryInterface $factory,
        RuntimeBrowserExtensionFeaturePolicy $featurePolicy,
        SqlBrowserExtensionPairingRepository $pairingRepo,
        BrowserExtensionContactImportService $importService,
    ): ?BrowserExtensionAiApiController {
        $pdo = $engineApi->getPdo();
        if ($pdo === null) {
            return null;
        }
        $limits = new AiRuntimeLimitsConfig($pdo);
        $integRepo = new SqlAiIntegrationRepository($pdo);
        $sanitizer = new AiOutputAndPromptSanitizer($limits);
        $auditLogger = new SqlAiChatAuditLogger($pdo, $sanitizer);
        $quota = new AiQuotaAndCircuitBreakerService($limits, $pdo);
        $availGate = new AiChatAvailabilityGate($pdo, $integRepo, $guard, $limits);
        $transport = new PinnedCurlJsonTransport();
        $vision = new AiVisionExtractionService($availGate, $quota, $limits, $transport, $auditLogger);
        $speech = new AiSpeechTranscriptionService($availGate, $quota, $limits, $transport, $auditLogger);
        $subClient = AiCopilotApiFactory::createEngineSubRequestAdapter($engineApi, $session, $pdo);
        $prefill = new AiFormPrefillResolverService($subClient);
        $llmGateway = new LlmGatewayService($quota, $limits, $integRepo);
        $enricher = new BrowserExtensionAiEnricherService(
            $availGate,
            $llmGateway,
            $importService,
            $prefill,
            $vision,
            $speech,
            $limits,
            $sanitizer,
            $auditLogger
        );

        return new BrowserExtensionAiApiController(
            authorizer: new BrowserExtensionSessionAuthorizer($featurePolicy, $guard, $session, $factory),
            pairingRepository: $pairingRepo,
            enricherService: $enricher,
            visionService: $vision,
            factory: $factory,
        );
    }

    private static function hasCrudService(CentralEngineApiController $engineApi): bool
    {
        $ref = new ReflectionObject($engineApi);

        return $ref->hasProperty('crudService') && $ref->getProperty('crudService')->isInitialized($engineApi);
    }
}
