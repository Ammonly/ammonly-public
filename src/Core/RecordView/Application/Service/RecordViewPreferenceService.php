<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\RecordView\Domain\Repository\RecordViewRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Yiisoft\Session\SessionInterface;

/**
 * Resolves and caches the user's selected single-record view per module (L1 Session + L2 DB Preference).
 *
 * Ensures zero-flicker SSR when navigating between records or returning from DataGrid lists.
 *
 * @package App\Core\RecordView\Application\Service
 */
final readonly class RecordViewPreferenceService
{
    public function __construct(
        private RecordViewRepositoryInterface $repository,
        private ?SessionInterface $session = null,
    ) {
    }

    /**
     * Resolves the active view definition and persists explicit switches into L1 session + L2 DB.
     *
     * @param list<RecordViewDefinition> $availableViews Non-empty list of authorized views.
     */
    public function resolveActiveView(
        ?string $requestedSlug,
        int $userId,
        string $moduleName,
        array $availableViews,
        ?string $tablePrefix = null,
    ): RecordViewDefinition {
        $bySlug = [];
        foreach ($availableViews as $view) {
            $bySlug[$view->slug] = $view;
        }

        $explicit = $requestedSlug !== null && trim($requestedSlug) !== ''
            ? RecordViewDefinition::sanitizeSlug($requestedSlug)
            : null;
        if ($explicit !== null && isset($bySlug[$explicit])) {
            $this->persistSelection($userId, $moduleName, $explicit, $tablePrefix);

            return $bySlug[$explicit];
        }

        $cachedSlug = $this->readCachedSelection($userId, $moduleName, $tablePrefix);
        if ($cachedSlug !== null && isset($bySlug[$cachedSlug])) {
            return $bySlug[$cachedSlug];
        }

        return $this->resolveDefaultView($availableViews);
    }

    /**
     * Explicitly saves a preferred record view slug into L1 session and L2 database preferences.
     */
    public function persistSelection(
        int $userId,
        string $moduleName,
        string $viewSlug,
        ?string $tablePrefix = null,
    ): void {
        $cleanSlug = RecordViewDefinition::sanitizeSlug($viewSlug);
        $sessionKey = $this->buildSessionKey($userId, $moduleName, $tablePrefix);
        if ($this->session !== null && $this->session->isActive()) {
            $this->session->set($sessionKey, $cleanSlug);
        }
        if ($userId > 0) {
            $this->repository->saveUserPreferredView($userId, $moduleName, $cleanSlug, $tablePrefix);
        }
    }

    private function readCachedSelection(int $userId, string $moduleName, ?string $tablePrefix): ?string
    {
        $sessionKey = $this->buildSessionKey($userId, $moduleName, $tablePrefix);
        if ($this->session !== null && $this->session->isActive() && $this->session->has($sessionKey)) {
            $val = $this->session->get($sessionKey);
            if (is_string($val) && $val !== '') {
                return RecordViewDefinition::sanitizeSlug($val);
            }
        }

        if ($userId <= 0) {
            return null;
        }

        $persisted = $this->repository->readUserPreferredView($userId, $moduleName, $tablePrefix);
        if ($persisted !== null && $this->session !== null && $this->session->isActive()) {
            $this->session->set($sessionKey, $persisted);
        }

        return $persisted;
    }

    /**
     * @param list<RecordViewDefinition> $availableViews
     */
    private function resolveDefaultView(array $availableViews): RecordViewDefinition
    {
        foreach ($availableViews as $view) {
            if ($view->isDefault) {
                return $view;
            }
        }

        return $availableViews[0];
    }

    private function buildSessionKey(int $userId, string $moduleName, ?string $tablePrefix): string
    {
        $prefix = trim((string) ($tablePrefix ?? AppTier::panel()->prefix()));

        return sprintf('record_view_pref.%s.%d.%s', $prefix, max(0, $userId), strtolower(trim($moduleName)));
    }
}
