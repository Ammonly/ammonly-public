<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;
use App\Modules\Panel\Identity\Structure\Domain\Model\StructureType;
use App\Modules\Panel\Identity\Structure\Domain\Repository\StructureMembershipRepositoryInterface;
use DateTimeImmutable;

/**
 * Hydrates StructureNode domain entities from raw database rows.
 *
 * @package App\Modules\Panel\Identity\Structure\Infrastructure\Repository
 */
final readonly class StructureNodeHydrator
{
    /**
     * @param StructureMembershipRepositoryInterface|null $membershipRepo Optional membership repository.
     */
    public function __construct(
        private ?StructureMembershipRepositoryInterface $membershipRepo = null
    ) {
    }

    /**
     * Hydrates raw database row into StructureNode entity.
     *
     * @param array<string, mixed> $row Raw database row.
     * @return StructureNode Hydrated entity.
     */
    public function hydrateNode(array $row): StructureNode
    {
        $id = (int) $row['id'];
        $typeStr = (string) ($row['structure_type'] ?? 'department');
        $type = StructureType::tryFrom($typeStr) ?? StructureType::DEPARTMENT;

        $node = new StructureNode(
            id: $id,
            name: (string) $row['name'],
            code: isset($row['code']) ? (string) $row['code'] : null,
            parentId: isset($row['parent_id']) ? (int) $row['parent_id'] : null,
            structureType: $type,
            description: isset($row['description']) ? (string) $row['description'] : null,
            logo: isset($row['logo']) && (string) $row['logo'] !== '' ? (string) $row['logo'] : null,
            sortOrder: (int) ($row['sort_order'] ?? 0),
            isActive: ($row['status'] ?? 'active') === 'active' && ((int) ($row['special_access'] ?? 1) === 1),
            createdAt: $this->parseDateTime($row['created_at'] ?? null),
            updatedAt: $this->parseDateTime($row['updated_at'] ?? null),
            createdBy: (int) ($row['created_by'] ?? 1),
            owner: (int) ($row['owner'] ?? 1),
            ownerType: (string) ($row['owner_type'] ?? 'user'),
            coOwners: $this->parseCoOwners($row['co_owners'] ?? null),
            status: (string) ($row['status'] ?? 'active'),
            specialAccess: (int) ($row['special_access'] ?? 1),
            addressStreet: isset($row['address_street']) ? (string) $row['address_street'] : null,
            addressBuildingNumber: isset($row['address_building_number'])
                ? (string) $row['address_building_number'] : null,
            addressApartmentNumber: isset($row['address_apartment_number'])
                ? (string) $row['address_apartment_number'] : null,
            addressPostalCode: isset($row['address_postal_code']) ? (string) $row['address_postal_code'] : null,
            addressCity: isset($row['address_city']) ? (string) $row['address_city'] : null,
            addressCountry: isset($row['address_country']) ? (string) $row['address_country'] : null,
            addressLatitude: isset($row['address_latitude'])
                ? (float) $row['address_latitude'] : null,
            addressLongitude: isset($row['address_longitude'])
                ? (float) $row['address_longitude'] : null
        );

        $this->populateMembership($node, $id);

        return $node;
    }

    private function parseDateTime(mixed $val): ?DateTimeImmutable
    {
        return is_string($val) && $val !== '' ? new DateTimeImmutable($val) : null;
    }

    /**
     * @return list<int>
     */
    private function parseCoOwners(mixed $raw): array
    {
        if (empty($raw)) {
            return [];
        }
        $decoded = json_decode((string) $raw, true);
        return is_array($decoded) ? array_map('intval', $decoded) : [];
    }

    private function populateMembership(StructureNode $node, int $id): void
    {
        if ($this->membershipRepo === null) {
            return;
        }
        $users = $this->membershipRepo->getStructureUsers($id);
        $userIds = [];
        $userNames = [];
        foreach ($users as $u) {
            $userIds[] = (int) $u['id'];
            $userNames[] = (string) ($u['full_name'] ?? $u['email'] ?? ('User #' . $u['id']));
        }
        $node->setAssignedUsers($userIds, $userNames);
    }
}
