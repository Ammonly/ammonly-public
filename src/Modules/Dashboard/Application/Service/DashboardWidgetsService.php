<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Model\UserPreference;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Dashboard\Application\Service\Widget\CalendarWidgetDataLoader;
use App\Modules\Dashboard\Infrastructure\Repository\SqlDashboardWidgetCatalogRepository;
use Exception;
use PDO;

/**
 * Dashboard Widgets Service loading widget catalog definitions from `#29/#30`
 * (`SqlDashboardWidgetCatalogRepository`) and calendar availability via `SqlModuleCatalogReader`.
 *
 * @package App\Modules\Dashboard\Application\Service
 */
final readonly class DashboardWidgetsService implements DashboardWidgetsServiceInterface
{
    public const string PREF_KEY = 'dashboard.widgets';
    public const string MODULE_NAME = 'dashboard';
    public const string WIDGET_CURRENT = 'current_calendar_events';
    public const string WIDGET_OVERDUE = 'overdue_calendar_events';

    public const array DEFAULT_ACTIVE_WIDGETS = [
        self::WIDGET_CURRENT,
        self::WIDGET_OVERDUE,
    ];

    private CalendarWidgetDataLoader $calendarDataLoader;
    private SqlDashboardWidgetCatalogRepository $widgetCatalogRepo;
    private string $tablePrefix;
    private string $appProfile;

    public function __construct(
        private PDO $pdo,
        private UserPreferenceRepositoryInterface $preferenceRepository,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?PDO $userPdo = null,
        ?string $tablePrefix = null,
        ?string $appProfile = null,
        ?CalendarWidgetDataLoader $calendarDataLoader = null,
        ?SqlDashboardWidgetCatalogRepository $widgetCatalogRepo = null,
    ) {
        $tierResolver = new TierPrefixResolver();
        $this->tablePrefix = $tablePrefix ?? $tierResolver->resolvePrefix('calendar');
        $this->appProfile = $appProfile ?? AppTier::from('crm')->profileName();
        $this->widgetCatalogRepo = $widgetCatalogRepo
            ?? new SqlDashboardWidgetCatalogRepository($this->tablePrefix);
        $this->calendarDataLoader = $calendarDataLoader
            ?? new CalendarWidgetDataLoader($this->tablePrefix, null, null, $this->widgetCatalogRepo);
    }

    /**
     * Checks whether calendar features and widgets are active for the deployment profile via module catalog.
     */
    public function isCalendarAvailable(): bool
    {
        return $this->widgetCatalogRepo->isModuleActiveForProfile(
            $this->resolveActivePdo(),
            'calendar',
            $this->appProfile
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCurrentCalendarEvents(PermissionContext $context, int $limit = 5): array
    {
        if (!$this->isCalendarAvailable() || $context->actorUserId <= 0) {
            return [];
        }

        return $this->calendarDataLoader->getCurrentCalendarEvents(
            $this->resolveActivePdo(),
            $context->actorUserId,
            $limit
        );
    }

    public function getCurrentCalendarEventsCount(PermissionContext $context): int
    {
        if (!$this->isCalendarAvailable() || $context->actorUserId <= 0) {
            return 0;
        }

        return $this->calendarDataLoader->getCurrentCalendarEventsCount(
            $this->resolveActivePdo(),
            $context->actorUserId
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getOverdueCalendarEvents(PermissionContext $context, int $limit = 5): array
    {
        if (!$this->isCalendarAvailable() || $context->actorUserId <= 0) {
            return [];
        }

        return $this->calendarDataLoader->getOverdueCalendarEvents(
            $this->resolveActivePdo(),
            $context->actorUserId,
            $limit
        );
    }

    public function getOverdueCalendarEventsCount(PermissionContext $context): int
    {
        if (!$this->isCalendarAvailable() || $context->actorUserId <= 0) {
            return 0;
        }

        return $this->calendarDataLoader->getOverdueCalendarEventsCount(
            $this->resolveActivePdo(),
            $context->actorUserId
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getAvailableWidgets(int $userId, PermissionContext $context): array
    {
        if (!$this->isCalendarAvailable()) {
            return [];
        }

        $pdo = $this->resolveActivePdo();
        $catalog = $this->widgetCatalogRepo->loadCalendarWidgetCatalog($pdo, $this->appProfile);
        $activeKeys = $this->getActiveWidgetKeys($userId);
        $counts = [
            self::WIDGET_CURRENT => $this->getCurrentCalendarEventsCount($context),
            self::WIDGET_OVERDUE => $this->getOverdueCalendarEventsCount($context),
        ];

        $result = [];
        foreach ($catalog as $key => $def) {
            $result[$key] = [
                'key'         => $key,
                'name'        => (string) ($def['name'] ?? $key),
                'title'       => (string) ($def['title'] ?? $def['label'] ?? $key),
                'label'       => (string) ($def['label'] ?? $key),
                'description' => (string) ($def['description'] ?? ''),
                'icon'        => (string) ($def['icon'] ?? 'bi bi-calendar'),
                'badge_class' => (string) ($def['badge_class'] ?? 'bg-primary text-white'),
                'is_active'   => in_array($key, $activeKeys, true),
                'count'       => $counts[$key] ?? 0,
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getInactiveWidgets(int $userId, PermissionContext $context): array
    {
        $inactive = [];
        foreach ($this->getAvailableWidgets($userId, $context) as $item) {
            if (!$item['is_active']) {
                $inactive[] = $item;
            }
        }

        return $inactive;
    }

    /**
     * @return list<string>
     */
    public function getActiveWidgetKeys(int $userId): array
    {
        if (!$this->isCalendarAvailable()) {
            return [];
        }

        if ($userId > 0) {
            try {
                $scope = new PreferenceScope(userId: $userId, moduleName: self::MODULE_NAME);
                $raw = $this->preferenceRepository->findValue($scope, self::PREF_KEY);
                if (is_array($raw) && $raw !== []) {
                    return array_values(array_filter($raw, 'is_string'));
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        $catalog = $this->widgetCatalogRepo->loadCalendarWidgetCatalog($this->resolveActivePdo(), $this->appProfile);
        $defaults = [];
        foreach ($catalog as $key => $def) {
            if (!array_key_exists('default_active', $def) || (bool) $def['default_active']) {
                $defaults[] = $key;
            }
        }

        return $defaults !== [] ? $defaults : self::DEFAULT_ACTIVE_WIDGETS;
    }

    /**
     * @return list<string>
     */
    public function toggleWidget(int $userId, string $widgetKey, bool $enable): array
    {
        if (!$this->isCalendarAvailable()) {
            return [];
        }
        $catalog = $this->widgetCatalogRepo->loadCalendarWidgetCatalog($this->resolveActivePdo(), $this->appProfile);
        if (!isset($catalog[$widgetKey])) {
            return $this->getActiveWidgetKeys($userId);
        }

        $current = $this->getActiveWidgetKeys($userId);
        if ($enable) {
            if (!in_array($widgetKey, $current, true)) {
                $current[] = $widgetKey;
            }
        } else {
            $current = array_values(array_filter($current, static fn(string $k): bool => $k !== $widgetKey));
        }

        if ($userId > 0) {
            $scope = new PreferenceScope(userId: $userId, moduleName: self::MODULE_NAME);
            $pref = UserPreference::create($scope, self::PREF_KEY, $current);
            $this->preferenceRepository->save($pref);
        }

        return $current;
    }

    public function resolveActivePdo(): PDO
    {
        if (
            $this->instanceContextManager !== null
            && $this->instanceContextManager->isRemote()
            && $this->userPdo !== null
        ) {
            return $this->userPdo;
        }

        return $this->pdo;
    }
}
