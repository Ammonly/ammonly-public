<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\RecordStateLockPolicyInterface;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Installer\Service\WorkspaceExtensionBridge;
use PDO;

/**
 * Business-State Mutation Lock Guard (`OWASP ASVS 5.0` V8.1.2).
 *
 * Prevents unauthorized mutations (`POST`, `PUT`, `PATCH`, `DELETE`, bulk actions, line-item edits)
 * on records that are explicitly locked, archived/deleted in `special_access`, locked by declarative
 * `#19 system_picklists` option policies (honoring dual Field & Picklist-Value exemptions and
 * transition/unlock CBAC capabilities), or blocked by registered `RecordStateLockPolicyInterface` policies.
 *
 * @package App\Core\Api\Application\Security
 */
final readonly class BusinessRecordStateLockGuard
{
    private DeclarativeRecordStateLockEvaluator $declarativeEvaluator;

    /**
     * @param list<RecordStateLockPolicyInterface> $extraPolicies
     */
    public function __construct(
        private ?PDO $pdo = null,
        private string $tablePrefix = '',
        private array $extraPolicies = [],
        ?DeclarativeRecordStateLockEvaluator $declarativeEvaluator = null,
    ) {
        $this->declarativeEvaluator = $declarativeEvaluator
            ?? new DeclarativeRecordStateLockEvaluator($this->pdo, $this->tablePrefix);
    }

    public static function fromHandle(mixed $connection, string $tablePrefix = ''): self
    {
        return new self($connection instanceof PDO ? $connection : null, $tablePrefix);
    }

    /**
     * Evaluates whether a persisted record snapshot may be mutated or deleted.
     *
     * @param array<string, mixed>      $recordSnapshot
     * @param array<string, mixed>      $proposedChanges
     * @param array<int, FieldMetadata> $fields
     * @return string|null Machine error reason when locked, or `null` when mutable.
     */
    public function detectMutationBlockReason(
        string $moduleName,
        array $recordSnapshot,
        string $operation = 'edit',
        array $proposedChanges = [],
        array $fields = [],
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): ?string {
        $isArchivedOrDeleted = $operation !== 'edit_state'
            && isset($recordSnapshot['special_access'])
            && in_array((int) $recordSnapshot['special_access'], [2, 3], true);

        $builtInReason = match (true) {
            !empty($recordSnapshot['is_locked']) && !array_key_exists('is_locked', $proposedChanges)
                => 'RECORD_EXPLICITLY_LOCKED',
            $isArchivedOrDeleted => 'RECORD_ARCHIVED_OR_DELETED',
            default => null,
        };
        if ($builtInReason !== null) {
            return $builtInReason;
        }

        return $this->declarativeEvaluator->evaluate(
            $moduleName,
            $recordSnapshot,
            $operation,
            $proposedChanges,
            $fields,
            $context,
            $guard
        ) ?? $this->evaluateExtensionPolicies($moduleName, $recordSnapshot, $operation);
    }

    /** @param array<string, mixed> $recordSnapshot */
    private function evaluateExtensionPolicies(
        string $moduleName,
        array $recordSnapshot,
        string $operation,
    ): ?string {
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
}
