<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Presentation\Widgets;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\DeclarativeWidgetInterface;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutStatisticsRepositoryInterface;
use App\Modules\Panel\Security\AccountLockouts\Infrastructure\Repository\SqlAccountLockoutStatisticsRepository;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Base renderer for Security Account Lockouts Monitoring widgets.
 *
 * Provides tier-scoped statistics resolution and adaptive policy threshold lookup.
 */
abstract readonly class AbstractLockoutMonitoringWidgetRenderer implements DeclarativeWidgetInterface
{
    protected const string DATE_FORMAT = 'Y-m-d H:i:s';

    protected AccountLockoutStatisticsRepositoryInterface $statsRepository;
    protected ?PDO $pdo;
    protected string $defaultPrefix;

    public function __construct(
        AccountLockoutStatisticsRepositoryInterface|PDO $repository,
        protected TwigEnvironment $twig,
        protected ?SettingsRepositoryInterface $settingsRepository = null,
        ?string $tablePrefix = null,
        protected ?PermissionGuard $permissionGuard = null
    ) {
        $this->defaultPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if ($repository instanceof PDO) {
            $this->pdo = $repository;
            $this->statsRepository = new SqlAccountLockoutStatisticsRepository($repository, $this->defaultPrefix);
        } else {
            $this->pdo = null;
            $this->statsRepository = $repository;
        }
    }

    protected function canViewLockoutModule(PermissionContext $context): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, 'account_lockouts', 'account_lockouts');
    }

    protected function resolveActiveTier(ServerRequestInterface $request, PermissionContext $context): AppTier
    {
        if ($context->actorTierId === AppTier::panel()->tierId()) {
            $query = $request->getQueryParams();
            $rawTier = isset($query['tier']) && is_string($query['tier']) ? trim($query['tier']) : '';
            if ($rawTier !== '') {
                $parsed = AppTier::tryFromProfile($rawTier);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        return AppTier::tryFromTierId($context->actorTierId)
            ?? AppTier::tryFromPrefix($this->defaultPrefix)
            ?? AppTier::panel();
    }

    protected function resolveScopedStats(
        ServerRequestInterface $request,
        PermissionContext $context
    ): AccountLockoutStatisticsRepositoryInterface {
        $tier = $this->resolveActiveTier($request, $context);

        return $this->statsRepository->forTier($tier);
    }

    protected function resolveScopedSettings(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ?SettingsRepositoryInterface {
        if ($this->settingsRepository !== null) {
            return $this->settingsRepository;
        }
        if ($this->pdo === null) {
            return null;
        }
        $tier = $this->resolveActiveTier($request, $context);

        return new SqlSettingsRepository($this->pdo, $tier->prefix());
    }

    public static function resolveCutoffDate(string $range): ?string
    {
        return match ($range) {
            '7d'    => date(self::DATE_FORMAT, strtotime('-7 days')),
            '14d'   => date(self::DATE_FORMAT, strtotime('-14 days')),
            '60d'   => date(self::DATE_FORMAT, strtotime('-60 days')),
            '90d'   => date(self::DATE_FORMAT, strtotime('-90 days')),
            '180d'  => date(self::DATE_FORMAT, strtotime('-180 days')),
            '365d'  => date(self::DATE_FORMAT, strtotime('-365 days')),
            'all'   => null,
            default => date(self::DATE_FORMAT, strtotime('-30 days')),
        };
    }

    public static function resolveRangeLabel(string $range): string
    {
        return match ($range) {
            '7d'    => '7d',
            '14d'   => '14d',
            '60d'   => '60d',
            '90d'   => '90d',
            '180d'  => '180d',
            '365d'  => '365d',
            'all'   => 'All',
            default => '30d',
        };
    }
}
