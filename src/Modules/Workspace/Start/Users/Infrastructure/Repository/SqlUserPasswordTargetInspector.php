<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserPasswordTargetInspectorInterface;
use PDO;
use PDOException;

/**
 * Loads target user records across tiers for password change authorization, system-account, and SSO-only checks.
 */
final readonly class SqlUserPasswordTargetInspector implements UserPasswordTargetInspectorInterface
{
    private UserEntityHydrator $hydrator;

    public function __construct(
        private PDO $pdo,
        ?UserEntityHydrator $hydrator = null
    ) {
        $this->hydrator = $hydrator ?? new UserEntityHydrator();
    }

    /** {@inheritdoc} */
    public function inspectTarget(AppTier $tier, int $id): ?array
    {
        if (
            $id <= 0
            || (!\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                $tier, $this->pdo, 'mod_users_records'
            ) && \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns(
                $this->pdo, $tier->usersTable()
            ) === [])
        ) {
            return null;
        }

        $pdo = $this->pdo;
        $table = SqlIdentifierValidator::assertIdentifier($tier->usersTable());
        $cols = $this->buildSelectProjection($pdo, $tier, $table);
        $sql = "SELECT {$cols} FROM `{$table}` WHERE `id` = :id LIMIT 1";

        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (PDOException $e) {
            error_log('[SqlUserPasswordTargetInspector] Target lookup failed: ' . $e->getMessage());
            return null;
        }

        return $row === false ? null : $this->hydrateInspectedTarget($row, $id);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateInspectedTarget(array $row, int $fallbackId): array
    {
        $user = $this->hydrator->mapRowToUser($row);

        return [
            'id'                    => (int) ($user->getId() ?? $fallbackId),
            'username'              => $user->getUsername(),
            'allows_local_password' => $user->allowsLocalPasswordLogin(),
            'owner'                 => $user->getOwner() > 0 ? $user->getOwner() : 1,
            'special_access'        => $user->getSpecialAccess(),
            'entity'                => $user,
        ];
    }

    /** {@inheritdoc} */
    public function resolveHibpIntegrationMetadata(): array
    {
        $default = [
            'id' => null,
            'name' => 'Have I Been Pwned - Pwned Passwords',
            'url' => '/automation/integrations',
        ];
        $localPrefix = (new \App\Core\Tier\Application\Service\TierPrefixResolver(pdo: $this->pdo))->resolvePrefix();
        $integrationsTable = SqlIdentifierValidator::assertIdentifier($localPrefix . 'mod_integrations_records');

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `name` FROM `{$integrationsTable}` " .
                'WHERE `driver` IN (:d1, :d2) AND `special_access` = 1 ' .
                'ORDER BY `id` ASC LIMIT 1'
            );
            $stmt->execute([':d1' => 'haveibeenpwned', ':d2' => 'hibp']);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
        } catch (PDOException) {
            return $default;
        }

        if ($row === false || !isset($row['id']) || (int) $row['id'] <= 0) {
            return $default;
        }

        $recordId = (int) $row['id'];
        $name = isset($row['name']) && is_string($row['name']) && trim($row['name']) !== ''
            ? trim($row['name'])
            : $default['name'];

        return [
            'id' => $recordId,
            'name' => $name,
            'url' => '/automation/integrations/' . $recordId,
        ];
    }

    private function buildSelectProjection(PDO $pdo, AppTier $tier, string $table): string
    {
        $parts = ['`id`', '`username`', '`email`', '`password_hash`'];
        foreach (['status', 'special_access', 'owner', 'profile_id', 'locale'] as $optionalCol) {
            if (SqlUserColumnCapabilityInspector::hasColumn($pdo, $table, $optionalCol)) {
                $parts[] = "`{$optionalCol}`";
            }
        }
        $parts[] = $this->projectPrivilegeExpression($pdo, $tier, $table);
        $parts[] = SqlUserColumnCapabilityInspector::projectMfaColumn($pdo, $table);
        $parts[] = SqlUserColumnCapabilityInspector::projectAuthModeColumn($pdo, $table);

        return implode(', ', $parts);
    }

    private function projectPrivilegeExpression(PDO $pdo, AppTier $tier, string $table): string
    {
        return SqlUserColumnCapabilityInspector::projectSuperuserColumn($pdo, $tier, $table);
    }
}
