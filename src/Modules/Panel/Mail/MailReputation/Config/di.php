<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Modules\Panel\Mail\MailReputation\Application\Hook\MailReputationPostPersistActionHandler;

return [
    ModuleDiKeyAggregator::DI_PROFILES_KEY => ['all'],
    ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY => static fn(): array => [
        MailReputationPostPersistActionHandler::ACTION_TYPE => new MailReputationPostPersistActionHandler(),
    ],
];
