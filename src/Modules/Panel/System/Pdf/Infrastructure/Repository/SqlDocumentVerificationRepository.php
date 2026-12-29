<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\System\Pdf\Domain\Repository\DocumentVerificationRepositoryInterface;
use PDO;
use Exception;

/**
 * SQL persistence implementation of DocumentVerificationRepositoryInterface.
 *
 * @package App\Modules\Panel\System\Pdf\Infrastructure\Repository
 */
final class SqlDocumentVerificationRepository implements DocumentVerificationRepositoryInterface
{
    private readonly string $quotedVerificationTable;
    private readonly string $quotedTemplateTable;

    /**
     * SqlDocumentVerificationRepository constructor.
     *
     * @param PDO         $pdo         Active PDO database connection.
     * @param string|null $tablePrefix Optional active tier table prefix.
     */
    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->quotedVerificationTable = SqlIdentifierValidator::quote($prefix . 'mod_pdf_verification_records');
        $this->quotedTemplateTable = SqlIdentifierValidator::quote($prefix . 'mod_pdf_template_records');
    }

    /**
     * {@inheritdoc}
     */
    public function findByHashAndTouch(string $hash): ?array
    {
        if ($hash === '') {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT v.`id`, v.`document_hash`, v.`filename`, v.`module_name`, v.`record_id`, '
                . 'v.`template_id`, v.`checksum_sha256`, v.`verified_count`, v.`first_verified_at`, '
                . 'v.`last_verified_at`, v.`created_at`, t.`name` AS `template_name` '
                . 'FROM ' . $this->quotedVerificationTable . ' v '
                . 'LEFT JOIN ' . $this->quotedTemplateTable . ' t ON t.`id` = v.`template_id` '
                . 'WHERE v.`document_hash` = :hash LIMIT 1'
            );
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $storedHash = is_array($row) ? (string) ($row['document_hash'] ?? '') : '';
            if (is_array($row) && $storedHash !== '' && hash_equals($storedHash, $hash)) {
                $nowSql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                    ? 'CURRENT_TIMESTAMP'
                    : 'NOW(6)';
                $upd = $this->pdo->prepare(
                    'UPDATE ' . $this->quotedVerificationTable . ' SET '
                    . '`verified_count` = `verified_count` + 1, '
                    . "`first_verified_at` = COALESCE(`first_verified_at`, {$nowSql}), "
                    . "`last_verified_at` = {$nowSql} WHERE `id` = :id"
                );
                $upd->execute([':id' => $row['id']]);

                return $row;
            }
        } catch (Exception $e) {
            error_log('Failed to lookup or touch document verification record: ' . $e->getMessage());
        }

        return null;
    }
}
