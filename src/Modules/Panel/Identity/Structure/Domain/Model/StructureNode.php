<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Organizational Structure Node Domain Entity Aggregate.
 *
 * Represents an organizational unit, branch, department or role within company structure.
 *
 * @package App\Modules\Panel\Identity\Structure\Domain\Model
 */
final class StructureNode
{
    /**
     * @var array<int, StructureNode> Child structure nodes in tree hierarchy.
     */
    private array $children = [];

    /**
     * @var array<int, int> Assigned user IDs.
     */
    private array $assignedUserIds = [];

    /**
     * @var array<int, string> Assigned user full names preview.
     */
    private array $assignedUserNames = [];

    /**
     * StructureNode constructor.
     *
     * @param int|null $id Primary record ID.
     * @param string $name Node name.
     * @param string|null $code Unique internal code.
     * @param int|null $parentId Parent node ID.
     * @param StructureType $structureType Structure type enum.
     * @param string|null $description Optional description.
     * @param string|null $logo Optional logo asset path or URL.
     * @param int $sortOrder Sequence order integer.
     * @param bool $isActive Active state flag.
     * @param DateTimeImmutable|null $createdAt Creation timestamp.
     * @param DateTimeImmutable|null $updatedAt Modification timestamp.
     * @param int $createdBy Creator user ID.
     * @param int $owner Owner user ID.
     * @param string $ownerType Owner entity type ('user' or 'structure').
     * @param array<int, int> $coOwners Co-owner IDs.
     * @param string $status Node status.
     * @param int $specialAccess Special access flag.
     * @param string|null $addressStreet Street address.
     * @param string|null $addressBuildingNumber Building number.
     * @param string|null $addressApartmentNumber Apartment number.
     * @param string|null $addressPostalCode Postal code.
     * @param string|null $addressCity City / Locality.
     * @param string|null $addressCountry Country name.
     * @param float|null $addressLatitude GPS latitude.
     * @param float|null $addressLongitude GPS longitude.
     */
    public function __construct(
        private ?int $id,
        private string $name,
        private ?string $code = null,
        private ?int $parentId = null,
        private StructureType $structureType = StructureType::DEPARTMENT,
        private ?string $description = null,
        private ?string $logo = null,
        private int $sortOrder = 0,
        private bool $isActive = true,
        private ?DateTimeImmutable $createdAt = null,
        private ?DateTimeImmutable $updatedAt = null,
        private int $createdBy = 1,
        private int $owner = 1,
        private string $ownerType = 'user',
        private array $coOwners = [],
        private string $status = 'active',
        private int $specialAccess = 1,
        private ?string $addressStreet = null,
        private ?string $addressBuildingNumber = null,
        private ?string $addressApartmentNumber = null,
        private ?string $addressPostalCode = null,
        private ?string $addressCity = null,
        private ?string $addressCountry = null,
        private ?float $addressLatitude = null,
        private ?float $addressLongitude = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function getParentId(): ?int
    {
        return $this->parentId;
    }

    public function getStructureType(): StructureType
    {
        return $this->structureType;
    }

    /**
     * Alias for getStructureType.
     *
     * @return StructureType
     */
    public function getType(): StructureType
    {
        return $this->getStructureType();
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getLogo(): ?string
    {
        return $this->logo;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function isActive(): bool
    {
        return $this->isActive && $this->status === 'active' && $this->specialAccess === 1;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getSpecialAccess(): int
    {
        return $this->specialAccess;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCreatedBy(): int
    {
        return $this->createdBy;
    }

    public function getOwner(): int
    {
        return $this->owner;
    }

    public function getOwnerType(): string
    {
        return $this->ownerType;
    }

    /**
     * @return array<int, int>
     */
    public function getCoOwners(): array
    {
        return $this->coOwners;
    }

    /**
     * Adds child node to hierarchy.
     *
     * @param StructureNode $child Child node.
     * @return void
     */
    public function addChild(StructureNode $child): void
    {
        $this->children[] = $child;
    }

    /**
     * Gets child nodes array.
     *
     * @return array<int, StructureNode>
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    /**
     * Sets child nodes array.
     *
     * @param array<int, StructureNode> $children
     * @return void
     */
    public function setChildren(array $children): void
    {
        $this->children = $children;
    }

    /**
     * Sets assigned users metadata.
     *
     * @param array<int, int> $userIds User IDs.
     * @param array<int, string> $userNames User full names preview.
     * @return void
     */
    public function setAssignedUsers(array $userIds, array $userNames = []): void
    {
        $this->assignedUserIds = array_values(array_unique(array_map('intval', $userIds)));
        $this->assignedUserNames = $userNames;
    }

    /**
     * @return array<int, int>
     */
    public function getAssignedUserIds(): array
    {
        return $this->assignedUserIds;
    }

    /**
     * @return array<int, string>
     */
    public function getAssignedUserNames(): array
    {
        return $this->assignedUserNames;
    }

    /**
     * Gets count of assigned users.
     *
     * @return int
     */
    public function getAssignedUsersCount(): int
    {
        return count($this->assignedUserIds);
    }

    /**
     * Checks whether this node has at least one assigned user (Rule 1).
     *
     * @return bool True if node has at least one active user.
     */
    public function hasAssignedUsers(): bool
    {
        return count($this->assignedUserIds) > 0;
    }

    public function getAddressStreet(): ?string
    {
        return $this->addressStreet;
    }

    public function getAddressBuildingNumber(): ?string
    {
        return $this->addressBuildingNumber;
    }

    public function getAddressApartmentNumber(): ?string
    {
        return $this->addressApartmentNumber;
    }

    public function getAddressPostalCode(): ?string
    {
        return $this->addressPostalCode;
    }

    public function getAddressCity(): ?string
    {
        return $this->addressCity;
    }

    public function getAddressCountry(): ?string
    {
        return $this->addressCountry;
    }

    public function getAddressLatitude(): ?float
    {
        return $this->addressLatitude;
    }

    public function getAddressLongitude(): ?float
    {
        return $this->addressLongitude;
    }

    /**
     * Serializes node entity to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                       => $this->id,
            'name'                     => $this->name,
            'code'                     => $this->code,
            'parent_id'                => $this->parentId,
            'structure_type'           => $this->structureType->value,
            'structure_type_label'     => $this->structureType->label(),
            'description'              => $this->description,
            'logo'                     => $this->logo,
            'sort_order'               => $this->sortOrder,
            'status'                   => $this->status,
            'special_access'           => $this->specialAccess,
            'is_active'                => $this->isActive(),
            'address_street'           => $this->addressStreet,
            'address_building_number'  => $this->addressBuildingNumber,
            'address_apartment_number' => $this->addressApartmentNumber,
            'address_postal_code'      => $this->addressPostalCode,
            'address_city'             => $this->addressCity,
            'address_country'          => $this->addressCountry,
            'address_latitude'         => $this->addressLatitude,
            'address_longitude'        => $this->addressLongitude,
            'assigned_users_count'     => count($this->assignedUserIds),
            'assigned_user_names'      => $this->assignedUserNames,
            'has_assigned_users'       => $this->hasAssignedUsers(),
            'children'                 => array_map(
                static fn(StructureNode $c): array => $c->toArray(),
                $this->children
            ),
        ];
    }
}
