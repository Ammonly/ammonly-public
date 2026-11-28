<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Application\Identity\UserIdentity;

/**
 * User Identity implementation for Yii3 CurrentUser container.
 *
 * @package App\Modules\User\Presentation\Web
 */
final readonly class Identity extends UserIdentity
{
}
