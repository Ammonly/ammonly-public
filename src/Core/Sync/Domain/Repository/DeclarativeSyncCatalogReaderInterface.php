<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain port reading declarative `#1061 sync_profiles` module lists, `picklist_map` status dictionaries,
 * built-in script manifests, and `#34` inquiry fallback codes without leaking PDO into Domain services.
 */
interface DeclarativeSyncCatalogReaderInterface
{
    /**
     * @return list<string>
     */
    public function readAuditTabSupportedModules(): array;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function readBuiltInScriptManifests(): array;

    /**
     * @return array<string, string>
     */
    public function readPicklistMap(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        string $fieldKey,
        string $direction = 'source_to_target',
        ?string $targetModule = null
    ): array;

    /**
     * @return array<string, mixed>
     */
    public function readModuleMetadata(
        string $sourceTier,
        string $targetTier,
        string $sourceModule,
        ?string $targetModule = null
    ): array;

    public function formatInquiryFallbackNumber(int $sequence): string;

    public function formatCartFallbackNumber(int $sequence): string;

    public function resolveBaseCurrency(): string;
}
