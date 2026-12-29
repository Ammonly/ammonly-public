<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Hydrated DTO for Customer Portal 2.0 actions (`#84 Calendar` slot booking, Shopping Lists, RMA thread replies).
 */
final class CmsPortalExtendedActionDto
{
    public string $subject = '';
    public string $slotStart = '';
    public int $durationMinutes = 60;
    public string $listName = '';
    public int $listId = 0;
    public string $message = '';

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'slot_start'       => $this->slotStart = trim((string) $value),
            'duration_minutes' => $this->durationMinutes = is_numeric($value) ? (int) $value : 60,
            'list_name'        => $this->listName = trim((string) $value),
            'list_id'          => $this->listId = is_numeric($value) ? (int) $value : 0,
            default            => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['slot_start', 'duration_minutes', 'list_name', 'list_id'], true);
    }
}
