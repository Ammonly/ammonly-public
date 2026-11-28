<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Grid\Widget\WidgetRegistry;
use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Model\UserPreference;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Exception;

/**
 * Manages grid widget layout states, user preferences, device detection and position persistence.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class GridWidgetLayoutManager
{
    public const string PREF_KEY_GRID_LAYOUT = 'grid_widgets_layout';

    private string $tablePrefix;

    /**
     * GridWidgetLayoutManager constructor.
     *
     * @param WidgetRegistry                         $widgetRegistry      Widget renderer registry.
     * @param PDO                                    $pdo                 PDO connection for layout updates.
     * @param UserPreferenceRepositoryInterface|null $userPreferencesRepo Optional user preference repository.
     * @param string|null                            $tablePrefix         Optional database table prefix.
     */
    public function __construct(
        private WidgetRegistry $widgetRegistry,
        private PDO $pdo,
        private ?UserPreferenceRepositoryInterface $userPreferencesRepo = null,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /**
     * Resolves saved widget layout and state preferences for a user in a module and device scope.
     *
     * @param int    $userId      Actor user ID.
     * @param string $moduleName  Machine module name.
     * @param string $deviceClass Target device class ('desktop', 'tablet', 'mobile').
     * @return array<string, mixed> Saved layout state.
     */
    public function resolveUserLayoutState(int $userId, string $moduleName, string $deviceClass = 'desktop'): array
    {
        if ($this->userPreferencesRepo === null || $userId <= 0 || $moduleName === '') {
            return [];
        }

        try {
            return $this->findUserLayoutPreference($userId, $moduleName, $deviceClass);
        } catch (Exception $e) {
            error_log('GridWidgetLayoutManager::resolveUserLayoutState error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Builds individual widget payload with user preferences merged.
     *
     * @param RelationGridMetadata   $rel           Base relation metadata.
     * @param ServerRequestInterface $request       Current HTTP request.
     * @param PermissionContext      $context       Security context.
     * @param array<int, mixed>      $userPositions User custom positions.
     * @param array<int, mixed>      $userParams    User custom parameters.
     * @param bool                   $renderHtml    Whether to render widget HTML or defer for lazy loading.
     * @return array<string, mixed>
     */
    public function buildWidgetData(
        RelationGridMetadata   $rel,
        ServerRequestInterface $request,
        PermissionContext      $context,
        array                  $userPositions,
        array                  $userParams,
        bool                   $renderHtml = true
    ): array {
        $relId = $rel->id;
        $params = $rel->widgetParams;

        if (isset($userParams[$relId]) && is_array($userParams[$relId])) {
            $params = array_merge($params, $userParams[$relId]);
            $rel = $rel->withWidgetParams($params);
        }

        $pos = isset($userPositions[$relId]) && is_array($userPositions[$relId]) ? $userPositions[$relId] : [];
        $posX = isset($pos['x']) ? (int) $pos['x'] : $rel->posX;
        $posY = isset($pos['y']) ? (int) $pos['y'] : $rel->posY;
        $width = isset($pos['w']) ? (int) $pos['w'] : $rel->width;
        $height = isset($pos['h']) ? (int) $pos['h'] : $rel->height;

        $html = $renderHtml ? $this->widgetRegistry->renderWidget($rel, $request, $context) : '';

        return [
            'relation_id'   => $rel->id,
            'name'          => $rel->name,
            'label'         => $rel->label,
            'widget_id'     => $rel->widgetId,
            'pos_x'         => $posX,
            'pos_y'         => $posY,
            'width'         => $width,
            'height'        => $height,
            'is_locked'     => $rel->isLocked,
            'widget_params' => $params,
            'html'          => $html,
            'lazy'          => !$renderHtml,
        ];
    }

    /**
     * Persists updated widget positions into user preferences for the specific device class.
     *
     * @param int                        $userId      Actor user ID.
     * @param string                     $moduleName  Target module machine name.
     * @param list<array<string, mixed>> $items       Positions items array.
     * @param string                     $deviceClass Target device class ('desktop', 'tablet', 'mobile').
     */
    public function saveUserPositions(
        int    $userId,
        string $moduleName,
        array  $items,
        string $deviceClass = 'desktop'
    ): void {
        if ($this->userPreferencesRepo === null) {
            return;
        }

        $userLayout = $this->resolveUserLayoutState($userId, $moduleName, $deviceClass);
        $positions = is_array($userLayout['positions'] ?? null) ? $userLayout['positions'] : [];

        foreach ($items as $item) {
            if (isset($item['relation_id'], $item['x'], $item['y'], $item['w'], $item['h'])) {
                $relId = (int) $item['relation_id'];
                $positions[$relId] = [
                    'x' => (int) $item['x'],
                    'y' => (int) $item['y'],
                    'w' => (int) $item['w'],
                    'h' => (int) $item['h'],
                ];
            }
        }

        $userLayout['positions'] = $positions;
        $scope = new PreferenceScope(
            userId: $userId,
            deviceFingerprint: $deviceClass,
            moduleName: $moduleName
        );
        $pref = UserPreference::create($scope, self::PREF_KEY_GRID_LAYOUT, $userLayout);
        $this->userPreferencesRepo->save($pref);
    }

    /**
     * Saves customized widget parameters for a user in module scope.
     *
     * @param int                  $userId
     * @param string               $moduleName
     * @param int                  $relationId
     * @param array<string, mixed> $newParams
     * @param string               $deviceClass
     */
    public function saveUserWidgetParams(
        int    $userId,
        string $moduleName,
        int    $relationId,
        array  $newParams,
        string $deviceClass
    ): void {
        if ($this->userPreferencesRepo === null) {
            return;
        }

        $userLayout = $this->resolveUserLayoutState($userId, $moduleName, $deviceClass);
        $allParams = is_array($userLayout['widget_params'] ?? null) ? $userLayout['widget_params'] : [];
        $existing = is_array($allParams[$relationId] ?? null) ? $allParams[$relationId] : [];
        $allParams[$relationId] = array_merge($existing, $newParams);
        $userLayout['widget_params'] = $allParams;

        $scope = new PreferenceScope(
            userId: $userId,
            deviceFingerprint: $deviceClass,
            moduleName: $moduleName
        );
        $pref = UserPreference::create($scope, self::PREF_KEY_GRID_LAYOUT, $userLayout);
        $this->userPreferencesRepo->save($pref);
    }

    /**
     * Resets user custom layout preferences for a module.
     */
    public function resetLayout(int $userId, string $moduleName, string $deviceClass, bool $allDevices): void
    {
        if ($this->userPreferencesRepo === null) {
            return;
        }

        if ($allDevices) {
            $scope = new PreferenceScope(userId: $userId, moduleName: $moduleName);
            $this->userPreferencesRepo->deleteByScope($scope, self::PREF_KEY_GRID_LAYOUT);
        } else {
            $scope = new PreferenceScope(
                userId: $userId,
                deviceFingerprint: $deviceClass,
                moduleName: $moduleName
            );
            $this->userPreferencesRepo->deleteByScope($scope, self::PREF_KEY_GRID_LAYOUT);
        }
    }

    /**
     * Resets custom user preferences (position, dimensions, widget_params) for a single widget relation.
     */
    public function resetSingleWidget(
        int    $userId,
        string $moduleName,
        int    $relationId,
        string $deviceClass,
        bool   $allDevices = true
    ): void {
        if ($this->userPreferencesRepo === null || $userId <= 0 || $moduleName === '' || $relationId <= 0) {
            return;
        }

        $devices = $allDevices ? ['desktop', 'tablet', 'mobile'] : [$deviceClass];

        foreach ($devices as $dev) {
            $userLayout = $this->resolveUserLayoutState($userId, $moduleName, $dev);
            if (empty($userLayout)) {
                continue;
            }

            $changed = false;
            if (isset($userLayout['positions'][$relationId])) {
                unset($userLayout['positions'][$relationId]);
                $changed = true;
            }
            if (isset($userLayout['widget_params'][$relationId])) {
                unset($userLayout['widget_params'][$relationId]);
                $changed = true;
            }

            if ($changed) {
                $scope = new PreferenceScope(
                    userId: $userId,
                    deviceFingerprint: $dev,
                    moduleName: $moduleName
                );
                $pref = UserPreference::create($scope, self::PREF_KEY_GRID_LAYOUT, $userLayout);
                $this->userPreferencesRepo->save($pref);
            }
        }
    }

    /**
     * Resets all widget layout cache preferences for the user.
     */
    public function resetAllUserCache(int $userId): void
    {
        if ($this->userPreferencesRepo !== null) {
            $scope = new PreferenceScope(userId: $userId);
            $this->userPreferencesRepo->deleteByScope($scope, self::PREF_KEY_GRID_LAYOUT);
        }
    }

    /**
     * Updates layout positions directly in p_core_relation_grid_records.
     *
     * @param list<array<string, mixed>> $items
     */
    public function updateDatabasePositions(array $items): void
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'core_relation_grid_records');
        $stmt = $this->pdo->prepare("
            UPDATE {$table}
            SET    `pos_x` = :pos_x,
                   `pos_y` = :pos_y,
                   `width` = :width,
                   `height` = :height
            WHERE  `id` = :id
        ");

        foreach ($items as $item) {
            if (isset($item['relation_id'], $item['x'], $item['y'], $item['w'], $item['h'])) {
                $stmt->execute([
                    ':id'     => (int) $item['relation_id'],
                    ':pos_x'  => (int) $item['x'],
                    ':pos_y'  => (int) $item['y'],
                    ':width'  => (int) $item['w'],
                    ':height' => (int) $item['h'],
                ]);
            }
        }
    }

    /**
     * Extracts and validates the device class from request query parameters, body, or headers.
     *
     * @param ServerRequestInterface $request HTTP request.
     * @param array<string, mixed>  $body    Optional parsed body.
     * @return string Validated device class ('desktop', 'tablet', or 'mobile').
     */
    public function extractDeviceClass(ServerRequestInterface $request, array $body = []): string
    {
        $queryParams = $request->getQueryParams();
        $headerDevice = $request->getHeaderLine('X-Device-Class');
        $candidate = (string) (
            $body['device_class']
            ?? $body['device']
            ?? $queryParams['device_class']
            ?? $queryParams['device']
            ?? ($headerDevice !== '' ? $headerDevice : 'desktop')
        );

        return in_array($candidate, ['desktop', 'tablet', 'mobile'], true) ? $candidate : 'desktop';
    }

    /**
     * Finds saved user layout preferences in device and module scopes.
     *
     * @return array<string, mixed>
     */
    private function findUserLayoutPreference(int $userId, string $moduleName, string $deviceClass): array
    {
        $deviceScope = new PreferenceScope(
            userId: $userId,
            deviceFingerprint: $deviceClass,
            moduleName: $moduleName
        );
        $val = $this->userPreferencesRepo?->findValue($deviceScope, self::PREF_KEY_GRID_LAYOUT);
        if (is_array($val) && !empty($val)) {
            return $val;
        }

        $globalScope = new PreferenceScope(userId: $userId, moduleName: $moduleName);
        $globalVal = $this->userPreferencesRepo?->findValue($globalScope, self::PREF_KEY_GRID_LAYOUT);
        return is_array($globalVal) ? $globalVal : [];
    }
}
