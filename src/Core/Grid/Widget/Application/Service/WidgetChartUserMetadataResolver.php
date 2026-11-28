<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Resolves user avatars and initials for user-grouped chart widget datasets strictly within the actor's tier.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetChartUserMetadataResolver
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Resolves avatars and initials for user ID groups in charts.
     *
     * @param list<string> $rawLabels
     * @return array{avatars: list<string|null>, initials: list<string>}
     */
    public function resolveUserMetadataForLabels(array $rawLabels, PermissionContext $context): array
    {
        $userIds = array_values(array_filter(
            $rawLabels,
            static fn(string $val): bool => ctype_digit($val) && (int) $val > 0
        ));

        if (empty($userIds)) {
            return [
                'avatars'  => array_fill(0, count($rawLabels), null),
                'initials' => array_fill(0, count($rawLabels), ''),
            ];
        }

        $map = $this->queryUsersMetadataMap($userIds, $context);
        $avatars = [];
        $initials = [];
        foreach ($rawLabels as $val) {
            $avatars[] = $map[$val]['avatar'] ?? null;
            $initials[] = $map[$val]['initials'] ?? '';
        }

        return [
            'avatars'  => $avatars,
            'initials' => $initials,
        ];
    }

    /**
     * @param list<string> $userIds
     * @return array<string, array{avatar: string|null, initials: string}>
     */
    private function queryUsersMetadataMap(array $userIds, PermissionContext $context): array
    {
        $tier = AppTier::tryFromTierId($context->actorTierId)
            ?? (new TierPrefixResolver())->resolveTier();
        $placeholders = implode(',', array_fill(0, count($userIds), '?'));
        $map = [];
        $this->probeUserTableForMetadata($tier->usersTable(), $userIds, $placeholders, $map);

        return $map;
    }

    /**
     * @param list<string>                                                  $userIds
     * @param array<string, array{avatar: string|null, initials: string}>   $map
     */
    private function probeUserTableForMetadata(
        string $tbl,
        array $userIds,
        string $placeholders,
        array &$map
    ): void {
        try {
            $quotedTable = SqlIdentifierValidator::quote($tbl);
            $sql = 'SELECT `id`, `avatar_url`, `initials`, `first_name`, `last_name`, `username` '
                . "FROM {$quotedTable} WHERE `id` IN ({$placeholders})";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($userIds);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $id = (string) $row['id'];
                if (!isset($map[$id])) {
                    $map[$id] = $this->extractUserMetaRow($row);
                }
            }
        } catch (Exception $e) {
            error_log('[WidgetChartUserMetadataResolver] probe failed: ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{avatar: string|null, initials: string}
     */
    private function extractUserMetaRow(array $row): array
    {
        $avatar = !empty($row['avatar_url']) ? (string) $row['avatar_url'] : null;
        $fName = (string) ($row['first_name'] ?? '');
        $lName = (string) ($row['last_name'] ?? '');
        $uName = (string) ($row['username'] ?? '');
        $initials = !empty($row['initials'])
            ? (string) $row['initials']
            : UserColorPalette::fallbackInitials($fName, $lName, $uName);

        return [
            'avatar'   => $avatar,
            'initials' => $initials,
        ];
    }
}
