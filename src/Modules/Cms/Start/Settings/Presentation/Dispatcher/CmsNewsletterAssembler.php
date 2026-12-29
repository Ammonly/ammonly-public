<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Cache\Adapter\ApcuWithFileFallbackCache;
use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Infrastructure\Repository\SqlCmsFormSubmissionRepository;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Cryptography\Psr16NonceCache;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Forms\Presentation\Api\CmsB2bLeadModalApiController;
use App\Modules\Cms\Start\Forms\Presentation\Api\CmsFormApiController;
use App\Modules\Cms\Start\Forms\Presentation\Web\CmsB2bLeadModalWebController;
use App\Modules\Cms\Start\Forms\Presentation\Web\CmsFormWebController;
use App\Modules\Cms\Start\Forms\Application\DTO\CmsNewsletterSubscribeDto;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterCustomerPreferenceService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterMailerService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterTokenService;
use App\Modules\Cms\Start\Forms\Application\Service\CmsNewsletterUnsubscribeService;
use App\Modules\Cms\Start\Forms\Infrastructure\Repository\SqlCmsNewsletterRepository;
use App\Modules\Cms\Start\Forms\Presentation\Api\CmsNewsletterApiController;
use App\Modules\Cms\Start\Forms\Presentation\Web\CmsNewsletterWebController;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Pages\Infrastructure\Repository\SqlCmsPageRepository;
use App\Modules\Cms\Start\Settings\Presentation\Web\CmsPrivacyHttpResponder;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\ArrayLoader;
use Yiisoft\Cache\File\FileCache;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Composition assembler wiring independent Tier 4 Storefront Newsletter services, controller, and route dispatcher.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final class CmsNewsletterAssembler
{
    /**
     * @param array{
     *     catalog: CmsCatalogService,
     *     cart: CmsCartService,
     *     account: CmsCustomerAccountService,
     *     sessionManager: CmsCustomerSessionManager,
     *     config: CmsConfigService,
     *     pages?: CmsPageService
     * } $services
     * @return array{
     *     newsletterService: CmsNewsletterService,
     *     unsubscribeService: CmsNewsletterUnsubscribeService,
     *     customerPreferenceService: CmsNewsletterCustomerPreferenceService,
     *     cmsFormIntakeService: CmsFormSubmissionIntakeService,
     *     powService: ?PowChallengeService,
     *     controller: CmsNewsletterWebController,
     *     leadController: CmsB2bLeadModalWebController,
     *     cmsFormController: CmsFormWebController,
     *     apiController: CmsNewsletterApiController,
     *     leadApiController: CmsB2bLeadModalApiController,
     *     cmsFormApiController: CmsFormApiController,
     *     routeDispatcher: CmsNewsletterRouteDispatcher
     * }
     */
    public static function create(
        PDO $pdo,
        BootstrapRouteDispatcher $d,
        array $services,
        ?TranslatorInterface $translator = null,
        ?CmsSyncOutboxService $outboxService = null,
        bool $isShopContext = true
    ): array {
        $twig = $d->twig ?? new TwigEnvironment(new ArrayLoader([]));
        $repository = new SqlCmsNewsletterRepository($pdo, CmsTierContext::prefix());
        $tokenService = new CmsNewsletterTokenService(pdo: $pdo, tier: CmsTierContext::tier());
        $mailSender = new SystemMailSenderService($pdo, tablePrefix: CmsTierContext::prefix());
        $mailerService = new CmsNewsletterMailerService(
            $mailSender,
            $tokenService,
            $services['config'],
            new TrustedDomainService(),
            $translator
        );
        $outbox = $outboxService ?? new CmsSyncOutboxService(null, $pdo);

        $residencyPolicy = new TierResidencyPolicy($pdo);
        $newsletterService = new CmsNewsletterService(
            $repository,
            $tokenService,
            $mailerService,
            $services['config'],
            outboxService: $outbox,
            residencyPolicy: $residencyPolicy
        );
        $unsubscribeService = new CmsNewsletterUnsubscribeService(
            $repository,
            $tokenService,
            $mailerService,
            $services['config'],
            outboxService: $outbox,
            residencyPolicy: $residencyPolicy
        );
        $customerPreferenceService = new CmsNewsletterCustomerPreferenceService(
            $repository,
            $newsletterService,
            $tokenService,
            outboxService: $outbox,
            vaultReadService: new OnDemandVaultReadService($pdo, $residencyPolicy),
            session: $d->session
        );

        [$powService, $enforcePow] = self::buildPowConfiguration($isShopContext ? $pdo : null);
        $responder = new CmsPrivacyHttpResponder(
            $twig, $d->psr17Factory, new RequestValidationService(), $services['catalog'], $services['cart'],
            $services['sessionManager'], $d->session, $services['config'], $services['account']
        );
        $controller = new CmsNewsletterWebController(
            $newsletterService, $unsubscribeService, $responder,
            new RequestValidationService(), $powService, $enforcePow, $services['config']
        );
        $pageSvc = ($services['pages'] ?? null) instanceof CmsPageService
            ? $services['pages']
            : new CmsPageService(new SqlCmsPageRepository($pdo));
        $cmsFormIntake = self::buildCmsFormIntakeService(
            $pdo, $residencyPolicy, $powService, $enforcePow, $newsletterService
        );
        $leadController = new CmsB2bLeadModalWebController(
            $cmsFormIntake, $responder, new RequestValidationService(), $services['config']
        );
        $cmsFormWeb = new CmsFormWebController(
            $pageSvc, $cmsFormIntake, $responder, new RequestValidationService(), $services['config'],
            null, $services['catalog'], $services['sessionManager'], $d->session
        );
        $routeDispatcher = new CmsNewsletterRouteDispatcher(
            $controller, $d->psr17Factory, $d->csrfMiddleware, $leadController, $cmsFormWeb
        );
        $apiController = new CmsNewsletterApiController(
            $d->psr17Factory, $newsletterService, $unsubscribeService, $services['config'], $powService, $enforcePow
        );
        $leadApiController = new CmsB2bLeadModalApiController(
            $d->psr17Factory, $cmsFormIntake, $services['config'], $residencyPolicy
        );
        $cmsFormApi = new CmsFormApiController(
            $d->psr17Factory, $pageSvc, $cmsFormIntake, $services['config'], $residencyPolicy,
            null, $services['catalog'], $services['sessionManager'], $d->session
        );

        return [
            'newsletterService'         => $newsletterService,
            'unsubscribeService'        => $unsubscribeService,
            'customerPreferenceService' => $customerPreferenceService,
            'cmsFormIntakeService'      => $cmsFormIntake,
            'powService'                => $enforcePow ? $powService : null,
            'controller'                => $controller,
            'leadController'            => $leadController,
            'cmsFormController'         => $cmsFormWeb,
            'apiController'             => $apiController,
            'leadApiController'         => $leadApiController,
            'cmsFormApiController'      => $cmsFormApi,
            'routeDispatcher'           => $routeDispatcher,
        ];
    }

    public static function createApiController(
        PDO $pdo,
        ResponseFactoryInterface $responseFactory,
        ?CmsConfigService $config = null,
        ?CmsSyncOutboxService $outboxService = null,
    ): CmsNewsletterApiController {
        $cfg = $config ?? new CmsConfigService();
        $repo = new SqlCmsNewsletterRepository($pdo, CmsTierContext::prefix());
        $tok = new CmsNewsletterTokenService(pdo: $pdo, tier: CmsTierContext::tier());
        $mailer = new CmsNewsletterMailerService(
            new SystemMailSenderService($pdo, tablePrefix: CmsTierContext::prefix()),
            $tok,
            $cfg,
            new TrustedDomainService()
        );
        $outbox = $outboxService ?? new CmsSyncOutboxService(null, $pdo);
        [$powService, $enforcePow] = self::buildPowConfiguration($pdo);

        $residencyPolicy = new TierResidencyPolicy($pdo);

        return new CmsNewsletterApiController(
            $responseFactory,
            new CmsNewsletterService(
                $repo, $tok, $mailer, $cfg, outboxService: $outbox, residencyPolicy: $residencyPolicy
            ),
            new CmsNewsletterUnsubscribeService(
                $repo,
                $tok,
                $mailer,
                $cfg,
                outboxService: $outbox,
                residencyPolicy: $residencyPolicy
            ),
            $cfg,
            $powService,
            $enforcePow
        );
    }

    public static function createLeadApiController(
        PDO $pdo,
        ResponseFactoryInterface $responseFactory,
        ?CmsConfigService $config = null,
    ): CmsB2bLeadModalApiController {
        $cfg = $config ?? new CmsConfigService();
        [$powService, $enforcePow] = self::buildPowConfiguration($pdo);
        $residencyPolicy = new TierResidencyPolicy($pdo);
        $intake = new CmsFormSubmissionIntakeService(
            new SqlCmsFormSubmissionRepository($pdo, CmsTierContext::tier(), $residencyPolicy),
            null,
            $powService,
            $enforcePow,
            null,
            CmsTierContext::tier()
        );

        return new CmsB2bLeadModalApiController($responseFactory, $intake, $cfg, $residencyPolicy);
    }

    private static function buildCmsFormIntakeService(
        PDO $pdo,
        TierResidencyPolicy $residencyPolicy,
        ?PowChallengeService $powService,
        bool $enforcePow,
        CmsNewsletterService $newsletterService,
    ): CmsFormSubmissionIntakeService {
        return new CmsFormSubmissionIntakeService(
            new SqlCmsFormSubmissionRepository($pdo, CmsTierContext::tier(), $residencyPolicy),
            null,
            $powService,
            $enforcePow,
            static fn(array $rec, array $doiClauses) => self::forwardDoiOptIn(
                $newsletterService,
                $rec,
                array_values($doiClauses)
            ),
            CmsTierContext::tier()
        );
    }

    /**
     * @param array<string, mixed>       $rec
     * @param list<array<string, mixed>> $doiClauses
     */
    private static function forwardDoiOptIn(
        CmsNewsletterService $newsletterService,
        array $rec,
        array $doiClauses,
    ): void {
        $email = isset($rec['email']) ? trim((string) $rec['email']) : '';
        $campaigns = self::extractDoiCampaignNames($rec, $doiClauses);
        if ($email === '' || $campaigns === []) {
            return;
        }
        $locale = (string) ($rec['language_code'] ?? 'en');
        $dto = (new CmsNewsletterSubscribeDto(
            email: $email,
            firstName: (string) ($rec['first_name'] ?? ''),
            lastName: (string) ($rec['last_name'] ?? ''),
            categories: $campaigns,
            source: (string) ($rec['source'] ?? 'cms_form'),
        ))->withLanguage($locale);
        $newsletterService->requestSubscription(
            $dto,
            $locale,
            (string) ($rec['ip_address'] ?? ''),
            '',
            null,
            is_string($rec['user_agent'] ?? null) ? $rec['user_agent'] : null
        );
    }

    /**
     * @param array<string, mixed>       $rec
     * @param list<array<string, mixed>> $doiClauses
     * @return list<string>
     */
    private static function extractDoiCampaignNames(array $rec, array $doiClauses): array
    {
        $campaigns = [];
        foreach ($doiClauses as $clause) {
            $camp = isset($clause['campaign_public_name']) ? trim((string) $clause['campaign_public_name']) : '';
            if ($camp !== '' && !in_array($camp, $campaigns, true)) {
                $campaigns[] = $camp;
            }
        }
        $fallbackCamp = isset($rec['campaign_public_name']) ? trim((string) $rec['campaign_public_name']) : '';
        if ($campaigns === [] && $fallbackCamp !== '') {
            $campaigns[] = $fallbackCamp;
        }

        return $campaigns;
    }

    /** @return array{0: ?PowChallengeService, 1: bool} */
    private static function buildPowConfiguration(?PDO $pdo): array
    {
        $prefix = CmsTierContext::prefix();
        $enforce = RuntimeSettingResolver::getBool('cms.newsletter_pow_enabled', $pdo, $prefix, true);
        if (AppSecretKeyResolver::resolveMasterKey(['SHOP_NEWSLETTER_SECRET']) === null) {
            return [null, false];
        }
        $rawDiff = (int) RuntimeSettingResolver::getFloat('cms.newsletter_pow_difficulty', $pdo, $prefix, 3.0);
        $complexity = $rawDiff >= 10
            ? min(500000, $rawDiff)
            : match (max(1, min(6, $rawDiff))) {
                1 => 5000,
                2 => 15000,
                3 => PowChallengeService::DIFFICULTY_EASY,
                4 => PowChallengeService::DIFFICULTY_MODERATE,
                5 => PowChallengeService::DIFFICULTY_HARD,
                default => 200000,
            };
        $ttl = min(3600, max(60, (int) RuntimeSettingResolver::getFloat(
            'cms.newsletter_pow_ttl_seconds',
            $pdo,
            $prefix,
            600.0
        )));
        $nonceDir = rtrim(InstanceConfigPaths::rootDir(), '/\\') . '/storage/runtime/pow_nonces';
        $nonceCache = new Psr16NonceCache(
            new ApcuWithFileFallbackCache((new FileCache($nonceDir))->withDirectoryLevel(0)),
            $nonceDir
        );
        $pow = new PowChallengeService(
            AppSecretKeyResolver::resolveDomainSigningKey(
                'ammonly-shop-newsletter-pow-v1',
                ['SHOP_NEWSLETTER_SECRET']
            ),
            $nonceCache,
            $complexity,
            $ttl
        );

        return [$pow, $enforce];
    }
}
