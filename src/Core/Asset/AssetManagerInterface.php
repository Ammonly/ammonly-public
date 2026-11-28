<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for asset URL resolution and cache-busting management.
 *
 * @package App\Core\Asset
 */
interface AssetManagerInterface
{
    /**
     * Resolves a public asset path into a versioned URL with automated cache busting.
     *
     * @param string $path Asset path relative to public directory.
     * @return string Versioned asset URL.
     */
    public function getAssetUrl(string $path): string;

    /**
     * Computes or retrieves W3C Subresource Integrity (SRI) sha384 hash for an asset.
     *
     * @param string $path Asset path relative to public directory.
     * @return string|null Base64-encoded sha384 SRI hash prefixed with 'sha384-', or null if missing.
     */
    public function getAssetIntegrity(string $path): ?string;
}
