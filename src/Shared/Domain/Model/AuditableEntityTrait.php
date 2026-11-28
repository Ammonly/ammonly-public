<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Universal auditable domain entity mixin offering shared audit, ownership and lifecycle state.
 *
 * Implements pure DDD Shared Kernel attributes without external framework dependencies.
 */
trait AuditableEntityTrait
{
    private const int SPECIAL_ACCESS_AVAILABLE = 1;

    public ?int $id = null;
    public int $owner = 1;
    public string $status = 'active';
    public int $specialAccess = 1;
    public ?string $createdAt = null;
    public ?string $updatedAt = null;
    public bool $isDefault = false;
    public bool $isActive = true;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): int
    {
        return $this->owner;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getSpecialAccess(): int
    {
        return $this->specialAccess;
    }

    public function getCreatedAt(): ?string
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?string
    {
        return $this->updatedAt;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function isAccessible(): bool
    {
        return $this->specialAccess === self::SPECIAL_ACCESS_AVAILABLE;
    }

    /**
     * Serializes standard audit properties to an associative dictionary.
     *
     * @return array<string, mixed>
     */
    public function getAuditAttributes(): array
    {
        return [
            'id' => $this->id,
            'owner' => $this->owner,
            'status' => $this->status,
            'special_access' => $this->specialAccess,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'is_default' => $this->isDefault,
            'is_active' => $this->isActive,
        ];
    }
}
