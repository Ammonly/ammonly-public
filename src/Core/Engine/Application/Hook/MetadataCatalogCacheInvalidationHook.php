<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cache\Service\RuntimeCachePurgerService;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Infrastructure\Cache\CompiledMetadataFileCleaner;
use App\Core\RecordView\Application\Service\ModuleViewDefaultsCacheService;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Closure;

/**
 * Purges the compiled module metadata cache (`runtime/cache/metadata_{profile}.php`, APCu tier keys) of the tier
 * whose dictionary was mutated through the Universal CRUD engine or picklist/currency dictionary services.
 */
final readonly class MetadataCatalogCacheInvalidationHook implements RecordLifecycleHookInterface
{
    /** @var list<string> All 8 metadata catalog modules compiled into `metadata_{profile}.php`. */
    public const array DICTIONARY_MODULES = [
        'system_fields',
        'system_modules',
        'system_sections',
        'system_picklists',
        'system_filters',
        'system_uitypes',
        'system_relations_1m',
        'system_widgets',
    ];
    /** @var list<string> */
    private const array AFTER_PHASES = ['after_create', 'after_update', 'after_delete'];

    /** @var Closure(AppTier): void */
    private Closure $purger;

    /** @param (Closure(AppTier): void)|null $purger Purges one tier; defaults to `RuntimeCachePurgerService`. */
    public function __construct(?Closure $purger = null, ?string $projectRoot = null)
    {
        $root = $projectRoot ?? dirname(__DIR__, 5);
        $this->purger = $purger ?? static function (AppTier $tier) use ($root): void {
            self::purgeCompiledTierMetadata($tier, $root);
        };
    }

    /** Purges compiled metadata files (with OPcache invalidation) and APCu tier cache for a given table prefix. */
    public static function purgeTierByPrefix(string $tablePrefix, ?string $projectRoot = null): void
    {
        $tier = AppTier::tryFromPrefix(strtolower(trim($tablePrefix)));
        if ($tier !== null) {
            self::purgeCompiledTierMetadata($tier, $projectRoot ?? dirname(__DIR__, 5));
        }
    }

    /** Purges compiled metadata files (including multi-tier hosting cache dir) and APCu tier cache. */
    public static function purgeCompiledTierMetadata(AppTier $tier, ?string $projectRoot = null): void
    {
        $root = $projectRoot ?? dirname(__DIR__, 5);
        RuntimeCachePurgerService::purgeTier($root, $tier, false);
        $file = (new TierStoragePathResolver())->getRuntimeCachePath($root) . '/metadata_' . $tier->value . '.php';
        CompiledMetadataFileCleaner::removeFile($file, true, 'MetadataCatalogCacheInvalidationHook');
        ModuleViewDefaultsCacheService::purgeTier($tier, $root);
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return in_array($moduleName, self::DICTIONARY_MODULES, true) && in_array($phase, self::AFTER_PHASES, true);
    }

    public function handle(RecordLifecycleHookContext $hookContext): array
    {
        $prefix = TierRegistry::extractTablePrefix(strtolower($hookContext->module->tableName));
        $tier = ($prefix !== null ? AppTier::tryFromPrefix($prefix) : null) ?? $hookContext->module->getTier();
        ($this->purger)($tier);

        return $hookContext->payload;
    }
}
