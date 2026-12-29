<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Thin delegate loading Workspace (`id = 2`) installation metadata from `config/tiers.php`.
 *
 * @return array<string, mixed>
 */
$tiersFile = dirname(__DIR__, 2) . '/config/tiers.php';
if (!is_file($tiersFile)) {
    $tiersFile = TierRegistry::defaultRepositoryRoot() . '/config/tiers.php';
}
/** @var array<string, array<string, mixed>> $tiers */
$tiers = require $tiersFile;

return $tiers['workspace'];
