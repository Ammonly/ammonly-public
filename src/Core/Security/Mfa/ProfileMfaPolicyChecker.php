<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * SQL-backed evaluator checking CBAC profile `require_mfa` policy across all 4 tiers.
 */
final readonly class ProfileMfaPolicyChecker implements ProfileMfaPolicyCheckerInterface
{
    private string $profilesTable;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolvedPrefix);
        if ($tier === null) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s" for ProfileMfaPolicyChecker.', $resolvedPrefix)
            );
        }
        $this->profilesTable = SqlIdentifierValidator::quote($tier->prefix() . 'mod_profiles_records');
    }

    /** {@inheritdoc} */
    public function isMfaRequiredForProfile(?int $profileId): bool
    {
        if ($profileId === null || $profileId <= 0) {
            return false;
        }

        $sql = "SELECT `require_mfa` FROM {$this->profilesTable} "
            . 'WHERE `id` = :pid AND `special_access` = 1 LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':pid' => $profileId]);
            $val = $stmt->fetchColumn();

            return $val !== false && (int) $val === 1;
        } catch (PDOException $e) {
            error_log('[ProfileMfaPolicyChecker] Query failed (failing closed): ' . $e->getMessage());
            return true;
        }
    }
}
