<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Grid\Widget\Domain\Repository\WidgetAggregationQueryRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetAggregationQueryRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves user avatars and initials for user-grouped chart widget datasets strictly within the actor's tier.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetChartUserMetadataResolver
{
    private WidgetAggregationQueryRepositoryInterface $repository;

    public function __construct(PDO|WidgetAggregationQueryRepositoryInterface $pdo)
    {
        $this->repository = $pdo instanceof WidgetAggregationQueryRepositoryInterface
            ? $pdo
            : new SqlWidgetAggregationQueryRepository($pdo);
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
        if ($userIds === []) {
            return [
                'avatars' => array_fill(0, count($rawLabels), null),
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

        return ['avatars' => $avatars, 'initials' => $initials];
    }

    /**
     * @param list<string> $userIds
     * @return array<string, array{avatar: string|null, initials: string}>
     */
    private function queryUsersMetadataMap(array $userIds, PermissionContext $context): array
    {
        $tier = AppTier::tryFromTierId($context->actorTierId) ?? (new TierPrefixResolver())->resolveTier();
        $rows = $this->repository->fetchUsersMetadataRows($tier->usersTable(), $userIds);
        $map = [];
        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id !== '' && !isset($map[$id])) {
                $map[$id] = $this->extractUserMetaRow($row);
            }
        }

        return $map;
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

        return ['avatar' => $avatar, 'initials' => $initials];
    }
}
