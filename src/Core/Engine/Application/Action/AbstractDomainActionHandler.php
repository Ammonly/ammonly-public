<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Action;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Audit\Application\Service\ActionAuditHashChainService;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\DomainActionHandlerInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Template-Method Base Handler for Domain Actions (`core_action_records`).
 *
 * Enforces fail-closed 4-pillar CBAC (`canView` + `canAction`), optional `BusinessRecordStateLockGuard`,
 * redacted payload sanitization, and automatic `SHA-256` hash-chained audit logging.
 *
 * @package App\Core\Engine\Application\Action
 */
abstract readonly class AbstractDomainActionHandler implements DomainActionHandlerInterface
{
    private const array SENSITIVE_KEY_FRAGMENTS = [
        'password',
        'secret',
        'token',
        'api_key',
        'private_key',
        'recovery_code',
        'backup_code',
        'authorization',
        'cookie',
        'csrf',
    ];

    public function __construct(
        protected ?PermissionGuard $permissionGuard = null,
        protected BusinessRecordStateLockGuard $stateLockGuard = new BusinessRecordStateLockGuard(),
        protected ?ActionAuditHashChainService $auditChain = null,
    ) {
    }

    /**
     * @param list<int>            $recordIds
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    final public function execute(
        string $moduleName,
        string $actionName,
        array $recordIds,
        array $payload,
        PermissionContext $context,
    ): array {
        if (
            $this->permissionGuard === null
            || !$context->isAuthenticated()
            || !$this->permissionGuard->canView($context, $moduleName, $moduleName)
            || !$this->permissionGuard->canAction($context, $actionName, $moduleName)
        ) {
            throw PermissionDeniedException::superuserRequired($moduleName . ':' . $actionName);
        }

        $result = $this->doExecute($moduleName, $actionName, $recordIds, $payload, $context);
        $this->recordAuditIfConfigured($moduleName, $actionName, $recordIds, $payload, $context);

        return $result;
    }

    /**
     * Concrete domain action execution logic implemented by subclasses.
     *
     * @param list<int>            $recordIds
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    abstract protected function doExecute(
        string $moduleName,
        string $actionName,
        array $recordIds,
        array $payload,
        PermissionContext $context,
    ): array;

    /**
     * @param list<int>            $recordIds
     * @param array<string, mixed> $payload
     */
    private function recordAuditIfConfigured(
        string $moduleName,
        string $actionName,
        array $recordIds,
        array $payload,
        PermissionContext $context,
    ): void {
        if ($this->auditChain === null) {
            return;
        }
        $tier = AppTier::tryFromTierId($context->actorTierId) ?? AppTier::from('panel');
        $plane = $tier->isControlPlane() ? ApiPlane::System : ApiPlane::User;
        $primaryId = $recordIds !== [] ? $recordIds[0] : null;

        $this->auditChain->recordAction(
            $tier,
            $plane,
            $context->getAuditActorUserId(),
            $moduleName,
            $actionName,
            $primaryId,
            [
                'ip_address' => $context->actorIp,
                'payload'    => [
                    'record_ids' => $recordIds,
                    'input'      => $this->redactSensitivePayload($payload),
                ],
            ]
        );
    }

    /**
     * Recursively masks sensitive keys before writing payloads into tamper-evident audit logs.
     *
     * @param array<int|string, mixed> $data
     * @return array<int|string, mixed>
     */
    private function redactSensitivePayload(array $data): array
    {
        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $sanitized[$key] = $this->redactSensitivePayload($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    private function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);

        return array_any(
            self::SENSITIVE_KEY_FRAGMENTS,
            static fn(string $fragment): bool => str_contains($lower, $fragment)
        );
    }
}
