<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;

/**
 * Infrastructure SQL gateway executing parameterized queries for RecordEmailLinkService.
 */
final readonly class SqlRecordEmailLinkRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function fetchRows(string $sql, array $params, string $logContext): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            /** @var array<int, array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log($logContext . ': ' . $e->getMessage());

            return [];
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function queryRows(string $sql, string $logContext): array
    {
        try {
            $stmt = $this->pdo->query($sql);
            /** @var array<int, array<string, mixed>>|false $rows */
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : false;

            return is_array($rows) ? $rows : [];
        } catch (Exception $e) {
            error_log($logContext . ': ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchRow(string $sql, array $params, string $logContext): ?array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            /** @var array<string, mixed>|false $row */
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return $row !== false ? $row : null;
        } catch (Exception $e) {
            error_log($logContext . ': ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed> $params */
    public function executeMutation(string $sql, array $params, string $logContext): bool
    {
        try {
            return $this->pdo->prepare($sql)->execute($params);
        } catch (Exception $e) {
            error_log($logContext . ': ' . $e->getMessage());

            return false;
        }
    }
}
