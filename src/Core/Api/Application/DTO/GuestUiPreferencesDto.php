<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Hydrated pre-authentication UI preferences payload (`POST /api/v1/guest/ui/preferences`).
 */
final class GuestUiPreferencesDto
{
    public ?string $theme = null;
    public ?string $locale = null;
}
