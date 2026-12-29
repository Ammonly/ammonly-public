<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Workspace\Marketing\Campaigns\Application\Hook\CampaignNewsletterMmLinkHook;
use Psr\Container\ContainerInterface;

return [
    ModuleDiKeyAggregator::DI_PROFILES_KEY => ['workspace'],
    ModuleDiKeyAggregator::RELATION_MM_HOOKS_KEY => static fn(ContainerInterface $c): array => (
        $c->has(PDO::class) && $c->has(MetadataRepositoryInterface::class)
            ? [new CampaignNewsletterMmLinkHook($c->get(PDO::class), $c->get(MetadataRepositoryInterface::class))]
            : []
    ),
];
