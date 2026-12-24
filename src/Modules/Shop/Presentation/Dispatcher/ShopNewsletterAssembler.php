<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Cache\Adapter\ApcuWithFileFallbackCache;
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
use App\Modules\Shop\Leads\Application\Service\ShopLeadSubmissionService;
use App\Modules\Shop\Leads\Infrastructure\Repository\SqlShopLeadSubmissionRepository;
use App\Modules\Shop\Leads\Presentation\Api\ShopLeadSubmissionApiController;
use App\Modules\Shop\Leads\Presentation\Web\ShopLeadSubmissionWebController;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterCustomerPreferenceService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterMailerService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterTokenService;
use App\Modules\Shop\Newsletter\Application\Service\ShopNewsletterUnsubscribeService;
use App\Modules\Shop\Newsletter\Infrastructure\Repository\SqlShopNewsletterRepository;
use App\Modules\Shop\Newsletter\Presentation\Api\ShopNewsletterApiController;
use App\Modules\Shop\Newsletter\Presentation\Web\ShopNewsletterWebController;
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
     *     config: StorefrontConfigService
     * } $services
     * @return array{
     *     newsletterService: ShopNewsletterService,
     *     unsubscribeService: ShopNewsletterUnsubscribeService,
     *     customerPreferenceService: ShopNewsletterCustomerPreferenceService,
     *     leadService: ShopLeadSubmissionService,
     *     powService: ?PowChallengeService,
     *     controller: ShopNewsletterWebController,
     *     leadController: ShopLeadSubmissionWebController,
     *     apiController: ShopNewsletterApiController,
     *     leadApiController: ShopLeadSubmissionApiController,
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
            $twig,
            $d->psr17Factory,
            new RequestValidationService(),
            $services['catalog'],
            $services['cart'],
            $services['sessionManager'],
            $d->session,
            $services['config'],
            $services['account']
        );
        $controller = new ShopNewsletterWebController(
            $newsletterService,
            $unsubscribeService,
            $responder,
            new RequestValidationService(),
            $powService,
            $enforcePow,
            $services['config']
        );
        $leadService = new ShopLeadSubmissionService(
            new SqlShopLeadSubmissionRepository($pdo, AppTier::shop()),
            $newsletterService
        );
        $leadController = new ShopLeadSubmissionWebController(
            $leadService,
            $responder,
            new RequestValidationService(),
            $powService,
            $enforcePow,
            $services['config']
        );
        $routeDispatcher = new ShopNewsletterRouteDispatcher(
            $controller,
            $d->psr17Factory,
            $d->csrfMiddleware,
            $leadController
        );

        $apiController = new ShopNewsletterApiController(
            $d->psr17Factory,
            $newsletterService,
            $unsubscribeService,
            $services['config'],
            $powService,
            $enforcePow
        );
        $leadApiController = new ShopLeadSubmissionApiController(
            $d->psr17Factory,
            $leadService,
            $services['config'],
            $powService,
            $enforcePow,
            $residencyPolicy
        );

        return [
            'newsletterService'         => $newsletterService,
            'unsubscribeService'        => $unsubscribeService,
            'customerPreferenceService' => $customerPreferenceService,
            'leadService'               => $leadService,
            'powService'                => $enforcePow ? $powService : null,
            'controller'                => $controller,
            'leadController'            => $leadController,
            'apiController'             => $apiController,
            'leadApiController'         => $leadApiController,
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
    ): ShopLeadSubmissionApiController {
        $cfg = $config ?? new StorefrontConfigService();
        [$powService, $enforcePow] = self::buildPowConfiguration($pdo);

        return new ShopLeadSubmissionApiController(
            $responseFactory,
            new ShopLeadSubmissionService(new SqlShopLeadSubmissionRepository($pdo, AppTier::shop())),
            $cfg,
            $powService,
            $enforcePow,
            new TierResidencyPolicy($pdo)
        );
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
