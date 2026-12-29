<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfEntityRecordRepositoryInterface;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfEntityRecordRepository;
use Exception;
use PDO;

/**
 * Persists handwritten canvas signature data into module entity records.
 *
 * @package App\Modules\Panel\System\Pdf\Application\Service
 */
final readonly class PdfSignatureService implements PdfSignatureServiceInterface
{
    public const int MAX_SIGNATURE_PAYLOAD_BYTES = 262144;
    private const string DATA_URI_PREFIX = 'data:image/png;base64,';
    private const string PNG_MAGIC_BYTES = "\x89PNG\r\n\x1a\n";

    private ?PdfEntityRecordRepositoryInterface $entityRecordRepo;

    /**
     * @param PDO|PdfEntityRecordRepositoryInterface|null $pdo             Database handle or entity record repository.
     * @param string|null                                 $tablePrefix     Optional database table prefix.
     * @param PermissionGuard|null                        $permissionGuard Optional central permission guard.
     */
    public function __construct(
        PDO|PdfEntityRecordRepositoryInterface|null $pdo = null,
        private ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        if ($pdo instanceof PdfEntityRecordRepositoryInterface) {
            $this->entityRecordRepo = $pdo;
        } else {
            $resolvedPdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
            $this->entityRecordRepo = $resolvedPdo !== null
                ? new SqlPdfEntityRecordRepository($resolvedPdo, $tablePrefix)
                : null;
        }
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

    /** {@inheritdoc} */
    public function persistSignature(
        string $module,
        int $recordId,
        string $signatureData,
        ?PermissionContext $context = null,
    ): bool {
        $cleanModule = strtolower(trim($module));
        $validInput = $this->entityRecordRepo !== null
            && $recordId > 0
            && preg_match('/^[a-z0-9_]{2,64}$/', $cleanModule) === 1
            && self::isValidPngDataUri($signatureData);
        if (!$validInput || $this->entityRecordRepo === null) {
            return false;
        }

        $persisted = false;
        try {
            $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix($cleanModule);
            if ($this->entityRecordRepo->hasSignatureColumn($cleanModule, $prefix)) {
                $row = $this->entityRecordRepo->findAvailableModuleSecurityRow($cleanModule, $recordId, $prefix);
                if ($row !== null && $this->isAuthorized($context, $cleanModule, $row)) {
                    $persisted = $this->entityRecordRepo->updateModuleRecordSignature(
                        $cleanModule,
                        $recordId,
                        $signatureData,
                        $prefix
                    );
                }
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $persisted;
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
