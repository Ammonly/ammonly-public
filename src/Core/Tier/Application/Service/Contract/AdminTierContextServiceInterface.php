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
    public const string TOAST_SESSION_KEY = 'admin_tier_switch_toast';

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
     * Builds clean target URL stripping legacy tier query parameters.
     *
     * @param AppTier $targetTier Target tier.
     * @param string|null $currentUri Optional current URI string.
     * @return string Normalized clean URI.
     */
    public function buildTierUrl(AppTier $targetTier, ?string $currentUri = null): string;

    /**
     * Queues a one-time bottom-right toast notification for the next rendered view.
     *
     * @param string               $messageKey Translation key or fallback message.
     * @param string               $type       Bootstrap toast level (info, success, warning, danger).
     * @param array<string, mixed> $params     Optional interpolation parameters.
     */
    public function queueTierToast(string $messageKey, string $type = 'info', array $params = []): void;

    /**
     * Consumes and clears any pending tier switch toast notification from session.
     *
     * @return array{key: string, type: string, params: array<string, mixed>}|null
     */
    public function consumePendingTierToast(): ?array;
}
