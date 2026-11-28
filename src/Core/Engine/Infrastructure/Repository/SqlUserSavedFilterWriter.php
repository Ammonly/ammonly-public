<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Repository\UserSavedFilterCreatorInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * PDO implementation persisting user-created module filters into `{prefix}core_filter_records`.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlUserSavedFilterWriter implements UserSavedFilterCreatorInterface
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
    }

    /** {@inheritDoc} */
    public function createSavedFilter(
        int $moduleId,
        string $label,
        array $visibleFields,
        array $conditions,
        array $options,
    ): int {
        $actorUserId = max(1, (int) ($options['actor_user_id'] ?? 1));
        $isPublic = (($options['scope'] ?? 'private') === 'public');
        $scope = $isPublic ? 'public' : 'private';
        $sortBy = SqlIdentifierValidator::isValid((string) ($options['sort_by'] ?? 'id'))
            ? (string) $options['sort_by']
            : 'id';
        $rawDir = strtoupper((string) ($options['sort_order'] ?? 'DESC'));
        $sortOrder = in_array($rawDir, ['ASC', 'DESC'], true) ? $rawDir : 'DESC';
        $perPage = max(5, min(500, (int) ($options['per_page'] ?? 15)));
        $slugBase = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '_', $label));
        $slugBase = trim($slugBase, '_');
        $uniqueName = substr(($slugBase !== '' ? $slugBase : 'view') . '_' . $actorUserId . '_' . time(), 0, 56)
            . '_' . random_int(10, 99);

        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_filter_records');
        $sql = "INSERT INTO {$quotedTable}
            (`module_id`, `name`, `label`, `icon_class`, `visible_fields`,
             `default_sort`, `default_order`, `per_page`, `is_default`, `is_system`,
             `status`, `scope`, `conditions`, `special_access`, `created_by`, `owner`, `is_shared`)
            VALUES
            (:module_id, :name, :label, :icon_class, :visible_fields,
             :default_sort, :default_order, :per_page, 0, 0,
             'active', :scope, :conditions, 1, :created_by, :owner, :is_shared)";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':module_id'      => $moduleId,
            ':name'           => $uniqueName,
            ':label'          => mb_substr(trim($label), 0, 128),
            ':icon_class'     => 'bi bi-funnel-fill',
            ':visible_fields' => (string) json_encode(array_values($visibleFields), JSON_UNESCAPED_UNICODE),
            ':default_sort'   => $sortBy,
            ':default_order'  => $sortOrder,
            ':per_page'       => $perPage,
            ':scope'          => $scope,
            ':conditions'     => (string) json_encode(array_values($conditions), JSON_UNESCAPED_UNICODE),
            ':created_by'     => $actorUserId,
            ':owner'          => $actorUserId,
            ':is_shared'      => $isPublic ? 1 : 0,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
