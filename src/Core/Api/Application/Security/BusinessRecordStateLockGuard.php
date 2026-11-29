<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\RecordStateLockPolicyInterface;
use App\Core\Installer\Service\WorkspaceExtensionBridge;
use PDO;

/**
 * Business-State Mutation Lock Guard (`OWASP ASVS 5.0` V8.1.2).
 *
 * Prevents direct API mutations (`PUT`, `PATCH`, `DELETE`) on records that are explicitly locked,
 * archived/deleted in `special_access`, finalized in immutable fiscal/accounting states,
 * or blocked by registered `RecordStateLockPolicyInterface` policies.
 *
 * @package App\Core\Api\Application\Security
 */
final readonly class BusinessRecordStateLockGuard
{
    /** @var list<string> Modules whose issued/closed states are legally/fiscally immutable. */
    private const array FISCAL_IMMUTABLE_MODULES = [
        'invoices',
        'shop_invoices',
        'credit_notes',
        'fiscal_receipts',
    ];

    /** @var list<string> Finalized status values blocking mutation on fiscal modules. */
    private const array FINALIZED_FISCAL_STATUSES = [
        'issued',
        'paid',
        'fiscalized',
        'accepted',
        'closed',
        'cancelled',
    ];

    /**
     * @param list<RecordStateLockPolicyInterface> $extraPolicies
     */
    public function __construct(
        private ?PDO $pdo = null,
        private string $tablePrefix = '',
        private array $extraPolicies = [],
    ) {
    }

    public static function fromHandle(mixed $connection, string $tablePrefix = ''): self
    {
        return new self($connection instanceof PDO ? $connection : null, $tablePrefix);
    }

    /**
     * Evaluates whether a persisted record snapshot may be mutated or deleted via API.
     *
     * @param array<string, mixed> $recordSnapshot
     * @return string|null Machine error reason when locked, or `null` when mutable.
     */
    public function detectMutationBlockReason(
        string $moduleName,
        array $recordSnapshot,
        string $operation = 'edit',
    ): ?string {
        $isArchivedOrDeleted = $operation !== 'edit_state'
            && isset($recordSnapshot['special_access'])
            && in_array((int) $recordSnapshot['special_access'], [2, 3], true);

        $builtInReason = match (true) {
            !empty($recordSnapshot['is_locked'])                         => 'RECORD_EXPLICITLY_LOCKED',
            $this->isKsefOrFiscalFinalized($moduleName, $recordSnapshot) => 'RECORD_FISCALLY_FINALIZED',
            $isArchivedOrDeleted                                         => 'RECORD_ARCHIVED_OR_DELETED',
            default                                                      => null,
        };
        if ($builtInReason !== null) {
            return $builtInReason;
        }

        $policies = [
            ...$this->extraPolicies,
            ...WorkspaceExtensionBridge::getRecordStateLockPolicies($this->pdo, $this->tablePrefix),
        ];
        foreach ($policies as $policy) {
            if ($policy instanceof RecordStateLockPolicyInterface) {
                $reason = $policy->detectMutationBlockReason($moduleName, $recordSnapshot, $operation);
                if ($reason !== null && $reason !== '') {
                    return $reason;
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function isKsefOrFiscalFinalized(string $moduleName, array $row): bool
    {
        $ksefRef = trim((string) ($row['ksef_number'] ?? $row['ksef_reference_number'] ?? ''));
        $ksefStatus = strtolower(trim((string) ($row['ksef_status'] ?? $row['fiscal_status'] ?? '')));
        if ($ksefRef !== '' || in_array($ksefStatus, ['accepted', 'submitted', 'fiscalized'], true)) {
            return true;
        }

        $docStatus = strtolower(trim((string) (
            $row['invoice_status'] ?? $row['document_status'] ?? $row['status'] ?? ''
        )));

        return in_array(strtolower(trim($moduleName)), self::FISCAL_IMMUTABLE_MODULES, true)
            && in_array($docStatus, self::FINALIZED_FISCAL_STATUSES, true);
    }
}
