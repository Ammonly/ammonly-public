<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object representing a single business card in `directory_cards` views
 * across any tier (team members, departments, branches, partners, or suppliers).
 */
final readonly class DirectoryCardItemDto
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public int $id,
        public string $title,
        public ?string $subtitle = null,
        public ?string $roleOrDepartment = null,
        public ?string $description = null,
        public ?string $imageUrl = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $address = null,
        public ?string $websiteUrl = null,
        public ?string $detailUrl = null,
        public array $tags = [],
    ) {
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'title'              => $this->title,
            'subtitle'           => $this->subtitle,
            'role_or_department' => $this->roleOrDepartment,
            'description'        => $this->description,
            'image_url'          => $this->imageUrl,
            'email'              => $this->email,
            'phone'              => $this->phone,
            'address'            => $this->address,
            'website_url'        => $this->websiteUrl,
            'detail_url'         => $this->detailUrl,
            'tags'               => $this->tags,
        ];
    }
}
