<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Layout\Domain\Contract\LayoutBlockProviderInterface;
use App\Core\Layout\Domain\Contract\LayoutRepositoryInterface;
use App\Core\Layout\Infrastructure\Repository\SqlLayoutRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Encapsulates multi-transport block and plugin row fetching (`LayoutRepositoryInterface`,
 * `LayoutBlockProviderInterface`, `TierApiClientInterface`, or `ApiClientInterface`) for `PositionManager`.
 */
final class PositionSourceAdapter
{
    private readonly LayoutRepositoryInterface|LayoutBlockProviderInterface
        |TierApiClientInterface|ApiClientInterface|null $source;

    /** @var array<string, array<int, string>> */
    private array $blocksCache = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $pluginsCache = [];

    public function __construct(
        LayoutRepositoryInterface|LayoutBlockProviderInterface
            |TierApiClientInterface|ApiClientInterface|PDO|null $source = null,
        ?string $tablePrefix = null,
        private readonly ?LayoutBlockProviderInterface $pluginProvider = null,
    ) {
        $this->source = $source instanceof PDO
            ? new SqlLayoutRepository($source, $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix())
            : $source;
    }

    public function hasConfiguredPlugins(): bool
    {
        $provider = $this->pluginProvider ?? $this->source;
        if ($provider instanceof LayoutRepositoryInterface) {
            return $provider->hasConfiguredWidgets();
        }

        return $provider !== null
            && method_exists($provider, 'hasConfiguredPluginsInDb')
            && $provider->hasConfiguredPluginsInDb() === true;
    }

    /**
     * @return array<int, string>
     */
    public function resolveBlocks(string $positionCode, string $themeName): array
    {
        $cacheKey = "{$positionCode}:{$themeName}";
        if (isset($this->blocksCache[$cacheKey])) {
            return $this->blocksCache[$cacheKey];
        }
        if ($this->source === null) {
            return [];
        }

        $blockClasses = [];
        try {
            $blockClasses = $this->queryBlocksFromSource($positionCode, $themeName);
        } catch (Exception $e) {
            error_log('Layout position block resolution failed: ' . $e->getMessage());
        }

        return $this->blocksCache[$cacheKey] = $blockClasses;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function resolvePlugins(string $positionCode, string $themeName = '*'): array
    {
        $cacheKey = "{$positionCode}:{$themeName}";
        if (isset($this->pluginsCache[$cacheKey])) {
            return $this->pluginsCache[$cacheKey];
        }
        $provider = $this->pluginProvider ?? $this->source;
        if ($provider instanceof LayoutRepositoryInterface) {
            return $this->pluginsCache[$cacheKey] = $provider->findPluginsForPosition($positionCode, $themeName);
        }
        /** @var list<array<string, mixed>> $plugins */
        $plugins = ($provider !== null && method_exists($provider, 'fetchPositionPluginsFromDb'))
            ? $provider->fetchPositionPluginsFromDb($positionCode, $themeName)
            : [];

        return $this->pluginsCache[$cacheKey] = $plugins;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchPluginByKey(string $pluginKey): ?array
    {
        $provider = $this->pluginProvider ?? $this->source;
        if ($provider instanceof LayoutRepositoryInterface) {
            return $provider->findPluginByKey($pluginKey);
        }

        return ($provider !== null && method_exists($provider, 'fetchPluginByKeyFromDb'))
            ? $provider->fetchPluginByKeyFromDb($pluginKey)
            : null;
    }

    /**
     * @return array<int, string>
     */
    private function queryBlocksFromSource(string $positionCode, string $themeName): array
    {
        if ($this->source instanceof LayoutRepositoryInterface) {
            return $this->source->findBlocksForPosition($positionCode, $themeName);
        }
        if ($this->source instanceof LayoutBlockProviderInterface) {
            return $this->source->fetchPositionBlocksFromDb($positionCode, $themeName);
        }

        return $this->queryBlocksViaApi($positionCode, $themeName);
    }

    /** @return array<int, string> */
    private function queryBlocksViaApi(string $positionCode, string $themeName): array
    {
        if ($this->source instanceof TierApiClientInterface) {
            $tier = (new TierPrefixResolver())->resolveTier();
            $res = $this->source->get(
                $tier,
                '/layout/positions/' . $positionCode,
                ['theme' => $themeName],
                ApiPlane::User
            );
            /** @var array<int, string> */
            return (array) ($res->data['blocks'] ?? $res->data);
        }
        if ($this->source instanceof ApiClientInterface) {
            $res = $this->source->get('/api/v1/layout/positions/' . $positionCode, ['theme' => $themeName]);
            /** @var array<int, string> */
            return (array) ($res['blocks'] ?? []);
        }

        return [];
    }
}
