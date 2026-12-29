<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Event\RecordEventListenerRegistry;
use App\Core\Event\SystemEventDispatcher;
use App\Modules\Workspace\Start\Users\Config\UserAndAuthBootstrapProvider as ModuleUserAndAuthBootstrapProvider;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Api\AuthApiController;
use App\Modules\Workspace\Start\Users\Presentation\Api\MfaApiController;
use App\Modules\Workspace\Start\Users\Presentation\Web\AuthController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Yiisoft\Access\AccessCheckerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Core adapter forwarding to modular UserAndAuthBootstrapProvider in Modules/User/User/Config.
 *
 * @package App\Core\Bootstrap\Provider
 */
final readonly class UserAndAuthBootstrapProvider
{
    private ModuleUserAndAuthBootstrapProvider $delegate;

    public function __construct(
        Psr17Factory $psr17Factory,
        SessionInterface $session,
        ?TierPrefixResolverInterface $tierResolver = null,
        ?RecordEventListenerRegistry $extensionRegistry = null,
    ) {
        $this->delegate = new ModuleUserAndAuthBootstrapProvider(
            $psr17Factory,
            $session,
            $tierResolver,
            $extensionRegistry
        );
    }

    /**
     * Initializes user repository, authentication, MFA, and system event dispatchers.
     *
     * @return array{
     *     0: AuthApiController,
     *     1: ?MfaApiController,
     *     2: AuthController,
     *     3: SystemEventDispatcher,
     *     4: SqlAuditRepository,
     *     5: CurrentUser,
     *     6: SqlUserRepository
     * }
     */
    public function initialize(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?AccessCheckerInterface $accessChecker = null
    ): array {
        return $this->delegate->initialize($pdo, $prefix, $sec, $accessChecker);
    }
}
