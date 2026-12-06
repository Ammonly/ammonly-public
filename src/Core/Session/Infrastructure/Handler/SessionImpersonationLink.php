<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Infrastructure\Handler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Links an impersonation session row to the user who is really holding it.
 *
 * During impersonation `user_id` carries the impersonated target, so a revocation that matches `user_id` alone
 * never reaches the impersonator's session and, the other way round, ends the session of an unrelated
 * administrator who merely impersonates a user with the same numeric id from another tier. The session row
 * therefore records `impersonator_user_id`, and the holder of a row is the impersonator when one is set.
 *
 * @package App\Core\Session\Infrastructure\Handler
 */
final readonly class SessionImpersonationLink
{
    public const string COLUMN = 'impersonator_user_id';
    public const string SESSION_KEY = 'impersonator_user_id';

    public static function isSupported(PDO $pdo, string $table): bool
    {
        return isset(SqlTableSchemaHelper::getTableColumns($pdo, $table)[self::COLUMN]);
    }

    /**
     * Records the impersonator of the session row after the session payload was written.
     *
     * @param array<string, mixed> $sessionVars
     */
    public static function sync(PDO $pdo, string $table, string $sessionToken, array $sessionVars): bool
    {
        if (!self::isSupported($pdo, $table)) {
            return true;
        }
        $impersonatorId = (int) ($sessionVars[self::SESSION_KEY] ?? 0);
        $qTable = SqlIdentifierValidator::quote($table);
        if ($impersonatorId <= 0) {
            $clearStmt = $pdo->prepare(
                "UPDATE {$qTable} SET `impersonator_user_id` = NULL "
                . 'WHERE `session` = :session AND `impersonator_user_id` IS NOT NULL'
            );
            $done = $clearStmt->execute([':session' => $sessionToken]);
            $clearStmt->closeCursor();

            return $done;
        }
        $stmt = $pdo->prepare(
            "UPDATE {$qTable} SET `impersonator_user_id` = :impersonator "
            . 'WHERE `session` = :session AND (`impersonator_user_id` IS NULL OR `impersonator_user_id` <> :current)'
        );
        $done = $stmt->execute([
            ':impersonator' => $impersonatorId, ':session' => $sessionToken, ':current' => $impersonatorId,
        ]);
        $stmt->closeCursor();

        return $done;
    }

    /**
     * SQL predicate selecting the session rows held by one user of the table's own tier.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    public static function holderClause(PDO $pdo, string $table, int $userId): array
    {
        if (!self::isSupported($pdo, $table)) {
            return ['`user_id` = :user_id', [':user_id' => $userId]];
        }

        return [
            '((`user_id` = :user_id AND `impersonator_user_id` IS NULL) OR `impersonator_user_id` = :holder_id)',
            [':user_id' => $userId, ':holder_id' => $userId],
        ];
    }
}
