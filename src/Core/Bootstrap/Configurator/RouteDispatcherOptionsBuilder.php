<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\ApiDispatcher;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Web\AuthController;
use App\Modules\Workspace\Start\Users\Presentation\Web\ImpersonationWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Builds API collections, route dispatcher options, and central dispatchers.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class RouteDispatcherOptionsBuilder
{
    /**
     * Merges core, feature, and commerce API controllers into a unified map.
     *
     * @param array<string, mixed> $coreApis
     * @param array<string, mixed> $featureApis
     * @param array<string, mixed> $commerceApis
     * @return array<string, mixed>
     */
    public function assembleApis(
        array $coreApis,
        array $featureApis,
        array $commerceApis
    ): array {
        return array_merge($coreApis, $featureApis, $commerceApis);
    }

    /**
     * Assembles route dispatcher options array.
     *
     * @param array<string, mixed> $featureSetup
     * @param array<string, mixed> $commerceSetup
     * @param array<string, mixed> $dashboard
     * @return array<string, mixed>
     */
    public function buildRouteDispatcherOptions(
        MetadataRepositoryInterface $metadataRepo,
        InstanceContextManager $instanceContextManager,
        array $featureSetup,
        array $commerceSetup,
        SecurityAndTemplateConfigurator $sec,
        ImpersonationWebController $impersonationWebController,
        array $dashboard
    ): array {
        return [
            'metadata'                        => $metadataRepo,
            'instance_context'                => $instanceContextManager,
            'dav_setup'                       => $featureSetup['dav_setup'] ?? null,
            'webmail_web'                     => $featureSetup['webmail_web'] ?? null,
            'webmail_htmx'                    => $featureSetup['webmail_htmx'] ?? null,
            'map_web'                         => $featureSetup['map_web'] ?? null,
            'map_htmx'                        => $featureSetup['map_htmx'] ?? null,
            'pdf_htmx'                        => $featureSetup['pdf_htmx'] ?? null,
            'pdf_web'                         => $featureSetup['pdf_web'] ?? null,
            'doc_verification'                => $featureSetup['doc_verification'] ?? null,
            'pdf_signature_htmx'              => $featureSetup['pdf_signature_htmx'] ?? null,
            'pdf_queue_htmx'                  => $featureSetup['pdf_queue_htmx'] ?? null,
            'mail_template_web'               => $featureSetup['mail_template_web'] ?? null,
            'calendar_rsvp_web'               => $featureSetup['calendar_rsvp_web'] ?? null,
            'access_web'                      => $featureSetup['access_web'] ?? null,
            'comments_htmx'                   => $featureSetup['comments_htmx'] ?? null,
            'mentions_web'                    => $featureSetup['mentions_web'] ?? null,
            'mentions_htmx'                   => $featureSetup['mentions_htmx'] ?? null,
            'comment_attachment_download_web' => $featureSetup['comment_attachment_download_web'] ?? null,
            'impersonation_web'               => $impersonationWebController,
            'dashboard_web'                   => $dashboard['web'],
            'dashboard_api'                   => $dashboard['api'],
            'dashboard_htmx'                  => $dashboard['htmx'],
            'tax_web'                         => $commerceSetup['tax_web'],
            'tax_htmx'                        => $commerceSetup['tax_htmx'],
            'discount_web'                    => $commerceSetup['discount_web'],
            'discount_htmx'                   => $commerceSetup['discount_htmx'],
            'inventory_web'                   => $commerceSetup['inventory_web'],
            'inventory_htmx'                  => $commerceSetup['inventory_htmx'],
            'inventory_items_htmx'            => $commerceSetup['inventory_items_htmx'],
            'mapping_web'                     => $commerceSetup['mapping_web'],
            'mapping_htmx'                    => $commerceSetup['mapping_htmx'],
            'quote_conversion_web'            => $commerceSetup['quote_conversion_web'],
            'currencies_web'                  => $commerceSetup['currencies_web'],
            'app_profile'                     => $sec->activeProfile->name,
        ];
    }

    /**
     * Builds DI container definitions for all route dispatcher controllers and middlewares.
     *
     * @param array<string, mixed> $dispatcherOptions
     * @param array<string, mixed> $context
     * @return array<class-string, object|null>
     */
    public function buildDispatcherDefinitions(
        string $basePath,
        ApiDispatcher $apiDispatcher,
        BootstrapEngineFactory $engineFactory,
        array $dispatcherOptions,
        array $context,
        SqlUserRepository $userRepository
    ): array {
        $factory = new BootstrapRouteDispatcherFactory(
            $context['psr17Factory'],
            $context['currentUser'],
            $context['session'],
            $userRepository
        );

        return $factory->buildControllerDefinitions(
            $context['sec'],
            $basePath,
            $context['secContext']['authController'],
            $apiDispatcher,
            $engineFactory,
            $dispatcherOptions
        );
    }

    /**
     * Instantiates and configures central route dispatcher.
     *
     * @param array<string, mixed> $dispatcherOptions
     * @param array<string, mixed> $context Core and security context.
     */
    public function createRouteDispatcher(
        string $basePath,
        ApiDispatcher $apiDispatcher,
        BootstrapEngineFactory $engineFactory,
        array $dispatcherOptions,
        array $context,
        SqlUserRepository $userRepository
    ): BootstrapRouteDispatcher {
        $factory = new BootstrapRouteDispatcherFactory(
            $context['psr17Factory'],
            $context['currentUser'],
            $context['session'],
            $userRepository
        );

        return $factory->create(
            $context['sec'],
            $basePath,
            $context['secContext']['authController'],
            $apiDispatcher,
            $engineFactory,
            $dispatcherOptions
        );
    }

    /**
     * Instantiates configured API Dispatcher middleware pipeline.
     *
     * @param array<string, mixed> $apis Extra API controllers.
     * @param array<string, mixed> $context Core and security context.
     * @param BootstrapEngineFactory $engineFactory
     * @param CentralEngineApiController $centralEngineApiController
     */
    public function createApiDispatcher(
        array $apis,
        array $context,
        BootstrapEngineFactory $engineFactory,
        CentralEngineApiController $centralEngineApiController
    ): ApiDispatcher {
        $factory = new BootstrapApiDispatcherFactory(
            $context['psr17Factory'],
            $context['currentUser'],
            $context['session'],
            $centralEngineApiController
        );

        return $factory->create(
            $apis,
            $context['secContext']['i18n'],
            $engineFactory,
            $context['sec'],
            $context['cacheHandler'],
            $context['prefix'],
            $context['pdo']
        );
    }
}
