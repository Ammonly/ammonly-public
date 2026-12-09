<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlDefaultUserRoleAssignmentRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Resolves configurable default user permission profile, record access rule, and structure node
 * from `{prefix}core_settings_records` (`default_user_profile_id`, `default_user_access_id`,
 * `default_user_structure_id`), failing closed when a referenced record is inactive or missing.
 *
 * @package App\Core\Access\Application\Service
 */
final readonly class DefaultUserRoleAssignmentResolver
{
    public const string KEY_PROFILE_ID = 'default_user_profile_id';
    public const string KEY_ACCESS_ID = 'default_user_access_id';
    public const string KEY_STRUCTURE_ID = 'default_user_structure_id';

    /**
     * @return array{profile_id: ?int, access_id: ?int, structure_id: ?int}
     */
    public static function resolve(
        PDO $pdo,
        string|AppTier $tierOrPrefix,
        ?int $fallbackProfileId = null,
        ?int $fallbackAccessId = null
    ): array {
        $tier = $tierOrPrefix instanceof AppTier
            ? $tierOrPrefix
            : (AppTier::tryFromPrefix($tierOrPrefix) ?? AppTier::tryFromProfile(strtolower(trim($tierOrPrefix))));
        if ($tier === null) {
            return ['profile_id' => null, 'access_id' => null, 'structure_id' => null];
        }
        $prefix = SqlIdentifierValidator::assertIdentifier($tier->prefix(), 'table_prefix');
        $repo = new SqlDefaultUserRoleAssignmentRepository($pdo);
        $configured = $repo->readConfiguredSettings($prefix);

        $profSetting = isset($configured[self::KEY_PROFILE_ID]) ? trim($configured[self::KEY_PROFILE_ID]) : '';
        $accSetting = isset($configured[self::KEY_ACCESS_ID]) ? trim($configured[self::KEY_ACCESS_ID]) : '';
        $strSetting = isset($configured[self::KEY_STRUCTURE_ID]) ? trim($configured[self::KEY_STRUCTURE_ID]) : '';

        return [
            'profile_id'   => $profSetting !== ''
                ? $repo->validateTargetId($prefix . 'mod_profiles_records', self::parsePositiveInt($profSetting))
                : $repo->resolveDefaultTargetId($prefix . 'mod_profiles_records', $fallbackProfileId),
            'access_id'    => $accSetting !== ''
                ? $repo->validateTargetId($prefix . 'mod_access_records', self::parsePositiveInt($accSetting))
                : $repo->resolveDefaultTargetId($prefix . 'mod_access_records', $fallbackAccessId),
            'structure_id' => $strSetting !== ''
                ? $repo->validateTargetId($prefix . 'mod_structure_records', self::parsePositiveInt($strSetting))
                : null,
        ];
    }

    private static function parsePositiveInt(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return null;
        }
        $val = (int) $trimmed;

        return $val > 0 ? $val : null;
    }
}
