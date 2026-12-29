<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Settings\Presentation\Api\SettingsApiController;
use App\Core\Translation\Application\Context\LocaleContext;
use App\Core\Translation\Domain\Contract\LocaleContextInterface;
use App\Core\Translation\Infrastructure\Source\DatabaseMessageSource;
use App\Core\Translation\Middleware\LocaleDetectionMiddleware;
use App\Core\Translation\Presentation\Api\TranslationApiController;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Api\LocaleApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Di\ServiceProviderInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\IntlMessageFormatter;
use Yiisoft\Translator\Message\Db\MessageSource as YiiDbMessageSource;
use Yiisoft\Translator\SimpleMessageFormatter;
use Yiisoft\Translator\Translator;
use Yiisoft\Translator\TranslatorInterface;
use Yiisoft\User\CurrentUser;

/**
 * I18nServiceProvider.
 *
 * Registers translation engine, database message source, locale context, and middleware.
 *
 * @package App\Core\Bootstrap\Provider
 */
final class I18nServiceProvider implements ServiceProviderInterface
{
    /**
     * @return array<string, mixed> Definitions mapping for PSR-11 container.
     */
    public function getDefinitions(): array
    {
        return [
            TranslationApiController::class => static fn(
                Psr17Factory $psr17,
                PDO $pdo
            ): TranslationApiController => new TranslationApiController($psr17, $pdo),

            SettingsApiController::class => static fn(
                Psr17Factory $psr17,
                PDO $pdo,
                PermissionGuard $permissionGuard,
                PermissionContextFactory $contextFactory
            ): SettingsApiController => new SettingsApiController(
                $psr17,
                new \App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository($pdo),
                permissionGuard: $permissionGuard,
                contextFactory: $contextFactory,
                catalogRepository: new \App\Core\Settings\Infrastructure\Repository\SqlSettingsCatalogRepository($pdo)
            ),

            LocaleContext::class => static fn(
                TranslationApiController $translationApi
            ): LocaleContext => new LocaleContext($translationApi),
            LocaleContextInterface::class => static fn(LocaleContext $c): LocaleContextInterface => $c,

            DatabaseMessageSource::class => static fn(
                TranslationApiController $translationApi
            ): DatabaseMessageSource => new DatabaseMessageSource(
                $translationApi,
                (new \App\Core\Tier\Application\Service\TierStoragePathResolver())
                    ->getTranslationsCachePath(dirname(__DIR__, 4))
            ),

            YiiDbMessageSource::class => static fn(
                ConnectionInterface $db,
                CacheInterface $cache
            ): YiiDbMessageSource => new YiiDbMessageSource($db, $cache),

            TranslatorInterface::class => static function (ContainerInterface $c): TranslatorInterface {
                $localeContext = $c->get(LocaleContext::class);
                $dbSource = $c->get(DatabaseMessageSource::class);
                $translator = new Translator(
                    locale: $localeContext->getLocale(),
                    fallbackLocale: 'en'
                );
                $formatter = extension_loaded('intl')
                    ? new IntlMessageFormatter()
                    : new SimpleMessageFormatter();
                $categories = [
                    'access', 'action', 'app', 'auth', 'builder', 'calendar',
                    'dashboard', 'engine', 'field', 'filter', 'mapping', 'menu',
                    'message', 'module', 'msg', 'picklist', 'profile', 'section',
                    'security', 'shop', 'shortcuts',
                ];
                foreach ($categories as $category) {
                    $translator->addCategorySources(new CategorySource($category, $dbSource, $formatter));
                }
                return $translator;
            },

            LocaleDetectionMiddleware::class => static fn(
                LocaleContext $ctx,
                TranslatorInterface $trans,
                SessionInterface $session
            ): LocaleDetectionMiddleware => new LocaleDetectionMiddleware($ctx, $trans, $session),

            LocaleApiController::class => static fn(
                LocaleContext $ctx,
                TranslatorInterface $trans,
                SessionInterface $session,
                CurrentUser $user,
                SqlUserRepository $userRepo,
                Psr17Factory $psr17
            ): LocaleApiController => new LocaleApiController(
                $ctx,
                $trans,
                $session,
                $user,
                $userRepo,
                $psr17
            ),
        ];
    }

    /**
     * @return array<string, mixed> Service extensions mapping.
     */
    public function getExtensions(): array
    {
        return [];
    }
}
