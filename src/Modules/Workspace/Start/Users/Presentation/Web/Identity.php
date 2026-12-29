<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Users\Application\Identity\UserIdentity;

/**
 * User Identity implementation for Yii3 CurrentUser container.
 *
 * @package App\Modules\Workspace\Start\Users\Presentation\Web
 */
final readonly class Identity extends UserIdentity
{
}
