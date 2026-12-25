<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Cache\Adapter\ApcuWithFileFallbackCache;
use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Infrastructure\Repository\SqlCmsFormSubmissionRepository;
use App\Core\Security\Captcha\PowChallengeService;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Cryptography\Psr16NonceCache;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Application\Service\OnDemandVaultReadService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Application\Service\SystemMailSenderService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Forms\Presentation\Api\ShopB2bLeadModalApiController;
use App\Modules\Shop\Forms\Presentation\Api\ShopCmsFormApiController;
use App\Modules\Shop\Forms\Presentation\Web\ShopB2bLeadModalWebController;
use App\Modules\Shop\Forms\Presentation\Web\ShopCmsFormWebController;
use App\Modules\Shop\Newsletter\Application\DTO\ShopNewsletterSubscribeDto;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterCustomerPreferenceService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterMailerService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterTokenService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterUnsubscribeService;
use App\Modules\Shop\Newsletter\Infrastructure\Repository\SqlShopNewsletterRepository;
use App\Modules\Shop\Newsletter\Presentation\Api\ShopNewsletterApiController;
use App\Modules\Shop\Newsletter\Presentation\Web\ShopNewsletterWebController;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Infrastructure\Repository\SqlShopPageRepository;
use App\Modules\Shop\Privacy\Presentation\Web\ShopPrivacyHttpResponder;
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
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final class ShopNewsletterAssembler
{
    /**
     * @param array{
     *     catalog: ShopCatalogService,
     *     cart: ShopCartService,
     *     account: ShopCustomerAccountService,
     *     sessionManager: ShopCustomerSessionManager,
     *     config: StorefrontConfigService,
     *     pages?: ShopPageService
     * } $services
     * @return array{
     *     newsletterService: ShopNewsletterService,
     *     unsubscribeService: ShopNewsletterUnsubscribeService,
     *     customerPreferenceService: ShopNewsletterCustomerPreferenceService,
     *     cmsFormIntakeService: CmsFormSubmissionIntakeService,
     *     powService: ?PowChallengeService,
     *     controller: ShopNewsletterWebController,
     *     leadController: ShopB2bLeadModalWebController,
     *     cmsFormController: ShopCmsFormWebController,
     *     apiController: ShopNewsletterApiController,
     *     leadApiController: ShopB2bLeadModalApiController,
     *     cmsFormApiController: ShopCmsFormApiController,
     *     routeDispatcher: ShopNewsletterRouteDispatcher
     * }
     */
    public static function create(
        PDO $pdo,
        BootstrapRouteDispatcher $d,
        array $services,
        ?TranslatorInterface $translator = null,
        ?ShopSyncOutboxService $outboxService = null,
        bool $isShopContext = true
    ): array {
        $twig = $d->twig ?? new TwigEnvironment(new ArrayLoader([]));
        $repository = new SqlShopNewsletterRepository($pdo, AppTier::shop()->prefix());
        $tokenService = new ShopNewsletterTokenService(pdo: $pdo, tier: AppTier::shop());
        $mailSender = new SystemMailSenderService($pdo, tablePrefix: AppTier::shop()->prefix());
        $mailerService = new ShopNewsletterMailerService(
            $mailSender,
            $tokenService,
            $services['config'],
            new TrustedDomainService(),
            $translator
        );
        $outbox = $outboxService ?? new ShopSyncOutboxService(new SqlShopSyncOutboxRepository($pdo), $pdo);

        $residencyPolicy = new TierResidencyPolicy($pdo);
        $newsletterService = new ShopNewsletterService(
            $repository,
            $tokenService,
            $mailerService,
            $services['config'],
            outboxService: $outbox,
            residencyPolicy: $residencyPolicy
        );
        $unsubscribeService = new ShopNewsletterUnsubscribeService(
            $repository,
            $tokenService,
            $mailerService,
            $services['config'],
            outboxService: $outbox,
            residencyPolicy: $residencyPolicy
        );
        $customerPreferenceService = new ShopNewsletterCustomerPreferenceService(
            $repository,
            $newsletterService,
            $tokenService,
            outboxService: $outbox,
            vaultReadService: new OnDemandVaultReadService($pdo, $residencyPolicy),
            session: $d->session
        );

        [$powService, $enforcePow] = self::buildPowConfiguration($isShopContext ? $pdo : null);
        $responder = new ShopPrivacyHttpResponder(
            $twig, $d->psr17Factory, new RequestValidationService(), $services['catalog'], $services['cart'],
            $services['sessionManager'], $d->session, $services['config'], $services['account']
        );
        $controller = new ShopNewsletterWebController(
            $newsletterService, $unsubscribeService, $responder,
            new RequestValidationService(), $powService, $enforcePow, $services['config']
        );
        $pageSvc = ($services['pages'] ?? null) instanceof ShopPageService
            ? $services['pages']
            : new ShopPageService(new SqlShopPageRepository($pdo));
        $cmsFormIntake = self::buildCmsFormIntakeService(
            $pdo, $residencyPolicy, $powService, $enforcePow, $newsletterService
        );
        $leadController = new ShopB2bLeadModalWebController(
            $cmsFormIntake, $responder, new RequestValidationService(), $services['config']
        );
        $cmsFormWeb = new ShopCmsFormWebController(
            $pageSvc, $cmsFormIntake, $responder, new RequestValidationService(), $services['config'],
            null, $services['catalog'], $services['sessionManager'], $d->session
        );
        $routeDispatcher = new ShopNewsletterRouteDispatcher(
            $controller, $d->psr17Factory, $d->csrfMiddleware, $leadController, $cmsFormWeb
        );
        $apiController = new ShopNewsletterApiController(
            $d->psr17Factory, $newsletterService, $unsubscribeService, $services['config'], $powService, $enforcePow
        );
        $leadApiController = new ShopB2bLeadModalApiController(
            $d->psr17Factory, $cmsFormIntake, $services['config'], $residencyPolicy
        );
        $cmsFormApi = new ShopCmsFormApiController(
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
        ?StorefrontConfigService $config = null,
        ?ShopSyncOutboxService $outboxService = null,
    ): ShopNewsletterApiController {
        $cfg = $config ?? new StorefrontConfigService();
        $repo = new SqlShopNewsletterRepository($pdo, AppTier::shop()->prefix());
        $tok = new ShopNewsletterTokenService(pdo: $pdo, tier: AppTier::shop());
        $mailer = new ShopNewsletterMailerService(
            new SystemMailSenderService($pdo, tablePrefix: AppTier::shop()->prefix()),
            $tok,
            $cfg,
            new TrustedDomainService()
        );
        $outbox = $outboxService ?? new ShopSyncOutboxService(new SqlShopSyncOutboxRepository($pdo), $pdo);
        [$powService, $enforcePow] = self::buildPowConfiguration($pdo);

        $residencyPolicy = new TierResidencyPolicy($pdo);

        return new ShopNewsletterApiController(
            $responseFactory,
            new ShopNewsletterService(
                $repo, $tok, $mailer, $cfg, outboxService: $outbox, residencyPolicy: $residencyPolicy
            ),
            new ShopNewsletterUnsubscribeService(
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
        ?StorefrontConfigService $config = null,
    ): ShopB2bLeadModalApiController {
        $cfg = $config ?? new StorefrontConfigService();
        [$powService, $enforcePow] = self::buildPowConfiguration($pdo);
        $residencyPolicy = new TierResidencyPolicy($pdo);
        $intake = new CmsFormSubmissionIntakeService(
            new SqlCmsFormSubmissionRepository($pdo, AppTier::shop(), $residencyPolicy),
            null,
            $powService,
            $enforcePow,
            null,
            AppTier::shop()
        );

        return new ShopB2bLeadModalApiController($responseFactory, $intake, $cfg, $residencyPolicy);
    }

    private static function buildCmsFormIntakeService(
        PDO $pdo,
        TierResidencyPolicy $residencyPolicy,
        ?PowChallengeService $powService,
        bool $enforcePow,
        ShopNewsletterService $newsletterService,
    ): CmsFormSubmissionIntakeService {
        return new CmsFormSubmissionIntakeService(
            new SqlCmsFormSubmissionRepository($pdo, AppTier::shop(), $residencyPolicy),
            null,
            $powService,
            $enforcePow,
            static fn(array $rec, array $doiClauses) => self::forwardDoiOptIn(
                $newsletterService,
                $rec,
                array_values($doiClauses)
            ),
            AppTier::shop()
        );
    }

    /**
     * @param array<string, mixed>       $rec
     * @param list<array<string, mixed>> $doiClauses
     */
    private static function forwardDoiOptIn(
        ShopNewsletterService $newsletterService,
        array $rec,
        array $doiClauses,
    ): void {
        $email = isset($rec['email']) ? trim((string) $rec['email']) : '';
        $campaigns = self::extractDoiCampaignNames($rec, $doiClauses);
        if ($email === '' || $campaigns === []) {
            return;
        }
        $locale = (string) ($rec['language_code'] ?? 'en');
        $dto = (new ShopNewsletterSubscribeDto(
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
        $prefix = AppTier::shop()->prefix();
        $enforce = RuntimeSettingResolver::getBool('shop.newsletter_pow_enabled', $pdo, $prefix, true);
        if (AppSecretKeyResolver::resolveMasterKey(['SHOP_NEWSLETTER_SECRET']) === null) {
            return [null, false];
        }
        $rawDiff = (int) RuntimeSettingResolver::getFloat('shop.newsletter_pow_difficulty', $pdo, $prefix, 3.0);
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
            'shop.newsletter_pow_ttl_seconds',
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
