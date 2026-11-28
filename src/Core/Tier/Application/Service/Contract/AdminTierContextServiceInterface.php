<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Contract for managing admin panel tier selection and execution context.
 *
 * @package App\Core\Tier\Application\Service\Contract
 */
interface AdminTierContextServiceInterface
{
    public const string SESSION_KEY = 'admin_active_tier';

    /**
     * Resolves the active application tier for administrative management.
     *
     * @param ServerRequestInterface|null $request Optional current HTTP server request.
     * @return AppTier The resolved active tier.
     */
    public function getActiveTier(?ServerRequestInterface $request = null): AppTier;

    /**
     * Explicitly sets the active tier in session state.
     *
     * @param AppTier $tier Target tier to activate.
     */
    public function setActiveTier(AppTier $tier): void;

    /**
     * Returns all available architectural tiers for administration.
     *
     * @return list<AppTier> Available tiers list.
     */
    public function getAllTiers(): array;

    /**
     * Builds target URL preserving current query and path with updated tier.
     *
     * @param AppTier $targetTier Target tier.
     * @param string|null $currentUri Optional current URI string.
     * @return string Normalized URI query string.
     */
    public function buildTierUrl(AppTier $targetTier, ?string $currentUri = null): string;
}
