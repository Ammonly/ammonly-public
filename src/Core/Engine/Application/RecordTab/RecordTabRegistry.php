<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\RecordTab;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RecordTabDescriptor;

/**
 * Central registry resolving CBAC-filtered `RecordTabDescriptor` tabs, `O(1)` badge counts,
 * and URL-addressable `?tab=<slug>` active state for single-record 360 workspaces.
 */
final readonly class RecordTabRegistry
{
    public function __construct(
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Resolves visible, CBAC-authorized tabs for `$module` in `$viewMode`.
     *
     * @param list<string>       $visibleRelationKeys
     * @param array<string, int> $badgeCounts
     * @return array{tabs: list<RecordTabDescriptor>, active_tab_id: ?string}
     */
    public function resolveWorkspaceTabs(
        ModuleMetadata $module,
        string $viewMode = 'detail',
        ?PermissionContext $context = null,
        array $visibleRelationKeys = [],
        ?string $requestedTabSlug = null,
        array $badgeCounts = [],
    ): array {
        $normalizedVisible = array_values(array_filter(array_map(
            static fn(string $k): string => strtolower(trim($k)),
            $visibleRelationKeys
        )));

        $descriptors = [];
        foreach ($module->getExtensionTabs($viewMode) as $rawTab) {
            $descriptor = RecordTabDescriptor::fromArray($rawTab);
            if ($descriptor->id === '' || !$this->isAuthorizedForTargetModule($descriptor, $context)) {
                continue;
            }
            $descriptors[] = $this->applyBadgeCount($descriptor, $badgeCounts);
        }

        if ($normalizedVisible !== []) {
            $filtered = array_values(array_filter(
                $descriptors,
                static fn(RecordTabDescriptor $t): bool => in_array(strtolower($t->id), $normalizedVisible, true)
                    || ($t->targetModuleName !== ''
                        && in_array(strtolower($t->targetModuleName), $normalizedVisible, true))
            ));
            if ($filtered !== []) {
                $descriptors = $filtered;
            }
        }

        return [
            'tabs'          => $descriptors,
            'active_tab_id' => $this->resolveActiveTabId($descriptors, $requestedTabSlug),
        ];
    }

    public function findTab(
        ModuleMetadata $module,
        string $tabSlug,
        string $viewMode = 'detail',
        ?PermissionContext $context = null,
    ): ?RecordTabDescriptor {
        $needle = strtolower(trim($tabSlug));
        if ($needle === '') {
            return null;
        }
        $resolved = $this->resolveWorkspaceTabs($module, $viewMode, $context);
        foreach ($resolved['tabs'] as $tab) {
            if (strtolower($tab->id) === $needle) {
                return $tab;
            }
        }

        return null;
    }

    /**
     * @param array<string, int> $badgeCounts
     */
    private function applyBadgeCount(RecordTabDescriptor $descriptor, array $badgeCounts): RecordTabDescriptor
    {
        if (isset($badgeCounts[$descriptor->id])) {
            return $descriptor->withBadgeCount($badgeCounts[$descriptor->id]);
        }
        $targetKey = strtolower($descriptor->targetModuleName);
        if ($targetKey !== '' && isset($badgeCounts[$targetKey])) {
            return $descriptor->withBadgeCount($badgeCounts[$targetKey]);
        }

        return $descriptor;
    }

    private function isAuthorizedForTargetModule(
        RecordTabDescriptor $descriptor,
        ?PermissionContext $context,
    ): bool {
        if ($descriptor->targetModuleName === '' || $this->permissionGuard === null || $context === null) {
            return true;
        }

        return $this->permissionGuard->canView($context, 'module', $descriptor->targetModuleName)
            || $this->permissionGuard->canView($context, $descriptor->targetModuleName);
    }

    /**
     * @param list<RecordTabDescriptor> $descriptors
     */
    private function resolveActiveTabId(array $descriptors, ?string $requestedTabSlug): ?string
    {
        if ($descriptors === []) {
            return null;
        }
        $cleanSlug = $requestedTabSlug !== null ? strtolower(trim($requestedTabSlug)) : '';
        if ($cleanSlug !== '') {
            foreach ($descriptors as $tab) {
                if (strtolower($tab->id) === $cleanSlug) {
                    return $tab->id;
                }
            }
        }

        return $descriptors[0]->id;
    }
}
