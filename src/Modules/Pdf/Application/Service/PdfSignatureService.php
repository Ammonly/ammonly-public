<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Persists handwritten canvas signature data into module entity records.
 *
 * @package App\Modules\Pdf\Application\Service
 */
final readonly class PdfSignatureService implements PdfSignatureServiceInterface
{
    public const int MAX_SIGNATURE_PAYLOAD_BYTES = 262144;
    private const string DATA_URI_PREFIX = 'data:image/png;base64,';
    private const string PNG_MAGIC_BYTES = "\x89PNG\r\n\x1a\n";

    private ?PDO $pdo;

    /**
     * @param PDO|null             $pdo             Database connection handle.
     * @param string|null          $tablePrefix     Optional database table prefix.
     * @param PermissionGuard|null $permissionGuard Optional central permission guard.
     */
    public function __construct(
        ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
        $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
    }

    /**
     * Validates that the provided signature payload is a strictly encoded PNG data URI within size bounds.
     */
    public static function isValidPngDataUri(string $signatureData): bool
    {
        if (
            $signatureData === ''
            || strlen($signatureData) > self::MAX_SIGNATURE_PAYLOAD_BYTES
            || !str_starts_with($signatureData, self::DATA_URI_PREFIX)
        ) {
            return false;
        }

        $rawBase64 = substr($signatureData, strlen(self::DATA_URI_PREFIX));
        $binary = $rawBase64 !== '' ? base64_decode($rawBase64, true) : false;

        return is_string($binary) && str_starts_with($binary, self::PNG_MAGIC_BYTES);
    }

    /**
     * {@inheritdoc}
     */
    public function persistSignature(
        string $module,
        int $recordId,
        string $signatureData,
        ?PermissionContext $context = null
    ): bool {
        $cleanModule = strtolower(trim($module));
        $validInput = $this->pdo !== null
            && $recordId > 0
            && preg_match('/^[a-z0-9_]{2,64}$/', $cleanModule) === 1
            && self::isValidPngDataUri($signatureData);
        if (!$validInput) {
            return false;
        }

        $persisted = false;
        try {
            $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix($cleanModule);
            $quotedTable = SqlIdentifierValidator::quote($prefix . 'mod_' . $cleanModule . '_records');

            if ($this->hasSignatureColumn($quotedTable)) {
                $persisted = $this->updateActiveAuthorizedRecord(
                    $quotedTable,
                    $cleanModule,
                    $recordId,
                    $signatureData,
                    $context
                );
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $persisted;
    }

    private function hasSignatureColumn(string $quotedTable): bool
    {
        if ($this->pdo === null) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare("SELECT `signature_data` FROM {$quotedTable} LIMIT 0");
            return $stmt !== false && $stmt->execute();
        } catch (Exception $e) {
            error_log($e->getMessage());
            return false;
        }
    }

    private function updateActiveAuthorizedRecord(
        string $quotedTable,
        string $module,
        int $recordId,
        string $signatureData,
        ?PermissionContext $context
    ): bool {
        $row = $this->fetchActiveRecord($quotedTable, $recordId);
        if ($row === null || !$this->isAuthorized($context, $module, $row)) {
            return false;
        }

        if ($this->pdo === null) {
            return false;
        }

        $upd = $this->pdo->prepare(
            'UPDATE ' . $quotedTable
            . ' SET `signature_data` = :sig WHERE `id` = :id AND `special_access` = 1'
        );

        return $upd->execute([':sig' => $signatureData, ':id' => $recordId]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchActiveRecord(string $quotedTable, int $recordId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        $rawTable = trim($quotedTable, '`');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $companyCol = isset($cols['company_id']) ? ', `company_id`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `owner`, `co_owners`, `created_by`, `special_access`{$companyCol} "
            . 'FROM ' . $quotedTable . ' WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isAuthorized(?PermissionContext $context, string $module, array $row): bool
    {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canField($context, $module, 'signature_data', 'write')
            && $this->permissionGuard->canRecord($context, ['module_name' => $module] + $row, 'edit');
    }
}
