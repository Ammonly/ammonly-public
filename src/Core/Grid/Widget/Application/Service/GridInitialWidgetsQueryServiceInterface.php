<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Domain\Model\WidgetTierScope;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Contract for resolving authorized initial lazy GridStack widget descriptors during SSR page render.
 *
 * Eliminates the client-side `/api/v1/engine/{module}/grid?lazy=1` waterfall round-trip on initial load
 * while preserving identical CBAC, tier-boundary, and user-preference layout rules.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
interface GridInitialWidgetsQueryServiceInterface
{
    /**
     * Resolves authorized lazy widget tile descriptors (`html: ''`, `lazy: true`) for SSR hydration.
     *
     * @return list<array<string, mixed>>
     */
    public function getInitialLazyWidgets(
        string $moduleName,
        ?int $activeTabId,
        WidgetTierScope $scope,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): array;
}
