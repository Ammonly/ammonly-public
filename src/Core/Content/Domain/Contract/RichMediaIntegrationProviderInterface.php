<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Tier-agnostic contract resolving active `#80 Integrations` configuration rows
 * (`{prefix}mod_integrations_records`) for rich media embeds (`youtube_embed`, etc.).
 */
interface RichMediaIntegrationProviderInterface
{
    /**
     * @return array{api_url: string, api_key: string, config: array<string, mixed>, driver?: string}|null
     */
    public function findActiveIntegration(string $driver): ?array;
}
