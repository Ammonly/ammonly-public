<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;

/**
 * Formats active organizational structure nodes into map marker payloads.
 */
final readonly class StructureMapPointFormatter
{
    /**
     * @param array<int, StructureNode> $nodes
     * @return list<array<string, mixed>>
     */
    public function collectActiveMapPoints(array $nodes, int $currentId): array
    {
        $currentNode = array_find($nodes, static fn(StructureNode $c): bool => (int) $c->getId() === $currentId);
        $currentParentId = $currentNode?->getParentId();
        $points = [];
        foreach ($nodes as $node) {
            $point = $this->buildMapPoint($node, $currentId, $currentParentId);
            if ($point !== null) {
                $points[] = $point;
            }
        }

        return $points;
    }

    /** @return array<string, mixed>|null */
    private function buildMapPoint(StructureNode $node, int $currentId, ?int $currentParentId): ?array
    {
        $lat = $node->getAddressLatitude();
        $lng = $node->getAddressLongitude();
        if ($lat === null || $lng === null) {
            return null;
        }

        $nodeId = (int) $node->getId();
        $isCurrent = ($nodeId === $currentId);
        $isParent = ($currentId > 0 && $currentParentId !== null && $nodeId === $currentParentId);
        $isChild = ($currentId > 0 && $node->getParentId() === $currentId);
        [$relation, $relationLabel] = match (true) {
            $isCurrent => ['current', 'Current Unit'],
            $isParent  => ['parent', 'Parent Unit'],
            $isChild   => ['child', 'Child Unit'],
            default    => ['other', 'Other Unit'],
        };

        return [
            'id'                       => $nodeId,
            'name'                     => $node->getName(),
            'code'                     => $node->getCode(),
            'structure_type'           => $node->getStructureType()->value,
            'structure_type_label'     => $node->getStructureType()->label(),
            'address_street'           => $node->getAddressStreet(),
            'address_building_number'  => $node->getAddressBuildingNumber(),
            'address_apartment_number' => $node->getAddressApartmentNumber(),
            'address_postal_code'      => $node->getAddressPostalCode(),
            'address_city'             => $node->getAddressCity(),
            'address_country'          => $node->getAddressCountry(),
            'address_latitude'         => $lat,
            'address_longitude'        => $lng,
            'is_current'               => $isCurrent,
            'is_related'               => ($isParent || $isChild),
            'relation'                 => $relation,
            'relation_label'           => $relationLabel,
            'assigned_users_count'     => $node->getAssignedUsersCount(),
            'assigned_user_names'      => $node->getAssignedUserNames(),
        ];
    }
}
