<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset\Bundle;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Assets\AssetBundle;

/**
 * Ammonly Core Production Minified Asset Bundle (Yiisoft\Assets).
 *
 * Encapsulates compiled production CSS (`ammonly.min.css`) and core shared JS (`ammonly-core.min.js`).
 *
 * @package App\Core\Asset\Bundle
 */
class AmmonlyCoreAsset extends AssetBundle
{
    public ?string $baseUrl = '/assets';

    public array $css = [
        'vendor/ammonly/ammonly.min.css',
    ];

    public array $js = [
        'vendor/ammonly/ammonly-core.min.js',
    ];

    public array $depends = [
        TablerAsset::class,
    ];
}
