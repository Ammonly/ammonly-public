<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset\Bundle;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Assets\AssetBundle;

/**
 * Tabler UI Asset Bundle.
 *
 * Encapsulates core Tabler CSS, Bootstrap Icons, and foundational theme styling.
 *
 * @package App\Core\Asset\Bundle
 */
class TablerAsset extends AssetBundle
{
    public ?string $baseUrl = '/assets';

    public array $css = [
        'vendor/tabler/tabler.min.css',
        'vendor/bootstrap-icons/bootstrap-icons.min.css',
        'css/tabler-custom.css',
    ];
}
