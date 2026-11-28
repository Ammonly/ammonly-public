<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Grid\Widget\Application\WidgetAggregationDataServiceInterface;
use App\Core\Grid\Widget\Application\WidgetListQueryServiceInterface;
use App\Core\Grid\Widget\Application\WidgetMapDataServiceInterface;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use PDO;
use Twig\Environment as TwigEnvironment;

/**
 * Contract for composition-root factories building tier-scoped WidgetRegistry instances
 * with domain and presentation widget renderers bound to a specific tier prefix.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
interface TierScopedWidgetRegistryFactoryInterface
{
    /**
     * @param array{
     *     aggregation: WidgetAggregationDataServiceInterface,
     *     list: WidgetListQueryServiceInterface,
     *     map: WidgetMapDataServiceInterface
     * } $queryServices
     */
    public function createForScope(
        PDO $pdo,
        WidgetTierScope $scope,
        array $queryServices,
        TwigEnvironment $twig,
        ?PermissionGuard $guard = null,
        ?UserPreferenceRepositoryInterface $userPreferencesRepo = null
    ): WidgetRegistry;
}
