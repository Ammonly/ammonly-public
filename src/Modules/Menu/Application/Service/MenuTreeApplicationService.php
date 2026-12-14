<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Menu\Domain\Model\MenuItem;
use App\Modules\Menu\Domain\Repository\MenuRepositoryInterface;

/**
 * Application service providing active hierarchical menu trees to presentation blocks.
 */
final readonly class MenuTreeApplicationService
{
    public function __construct(private MenuRepositoryInterface $menuRepository)
    {
    }

    /**
     * @return array<int, MenuItem>
     */
    public function getActiveMenuTree(): array
    {
        return $this->menuRepository->getActiveMenuTree();
    }
}
