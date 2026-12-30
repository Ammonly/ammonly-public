<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Plugin\Domain\Model\PluginManifest;

/**
 * Pure Domain read-only contract exposing discovered `PluginManifest` descriptors to Domain services.
 */
interface PluginDescriptorCatalogInterface
{
    /**
     * @return array<string, PluginManifest>
     */
    public function all(): array;

    public function findByKey(string $key): ?PluginManifest;

    /**
     * @param array<string, mixed> $widgetRow
     */
    public function findForRecord(array $widgetRow): ?PluginManifest;
}
