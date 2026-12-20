<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Dto\ChangeRecordPasswordDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordPasswordRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Security\Password\CompromisedPasswordValidatorInterface;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Modules\User\Domain\Repository\UserPasswordTargetInspectorInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Controller handling secure record-level password changes (OWASP ASVS v5 / NIST SP 800-63B).
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class RecordPasswordApiController
{
    use ApiResponseTrait;

    private const int MIN_PASSWORD_LENGTH = 12;
    private const int MAX_PASSWORD_LENGTH = 128;

    private ?RecordPasswordRepositoryInterface $passwordRepository;
    private CompromisedPasswordValidatorInterface $compromisedValidator;
    private RequestValidationService $validationService;
    private ?UserPasswordTargetInspectorInterface $targetInspector;
    private RecordPasswordAuthorizationPolicy $authPolicy;
    private ?\App\Modules\Security\Application\Service\AccountLockoutManager $lockoutManager;

    public function __construct(
        private ResponseFactoryInterface $factory,
        ?object $repoOrPdo = null,
        ?CompromisedPasswordValidatorInterface $compromisedValidator = null,
        private ?AuditRepositoryInterface $auditRepo = null,
        ?RequestValidationService $validationService = null,
        ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
        ?UserPasswordTargetInspectorInterface $targetInspector = null,
        private ?ReAuthenticationServiceInterface $reAuthService = null
    ) {
        $this->passwordRepository = EnginePresentationWiringFactory::resolveRecordPasswordRepository($repoOrPdo);
        $this->compromisedValidator = $compromisedValidator
            ?? EnginePresentationWiringFactory::createHibpValidator($repoOrPdo);
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->targetInspector = $targetInspector
            ?? EnginePresentationWiringFactory::resolveUserPasswordTargetInspector($repoOrPdo);
        $this->lockoutManager = EnginePresentationWiringFactory::resolveAccountLockoutManager($repoOrPdo);
        $this->authPolicy = new RecordPasswordAuthorizationPolicy(
            $permissionGuard,
            $this->passwordRepository,
            $this->session,
            $reAuthService
        );
    }

    /** Changes password for an administrator or user record. */
    public function actionChangePassword(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        $resolved = $this->resolveAuthorizedTargetModule($request, $module, $id, $context, true);

        return $resolved instanceof ResponseInterface
            ? $resolved
            : $this->processPasswordChange($request, $resolved, $id, $context);
    }

    private function processPasswordChange(
        ServerRequestInterface $request,
        string $effectiveModule,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, ChangeRecordPasswordDto::class);
        /** @var ChangeRecordPasswordDto $dto */
        $dto = $valResult->dto ?? new ChangeRecordPasswordDto();

        $validationError = $this->validatePasswordPolicy($dto->newPassword, $dto->confirmPassword);
        if ($validationError !== null) {
            $hibpMeta = $this->resolveHibpIntegrationMetadata();
            return $this->jsonResponse([
                'error'          => $validationError,
                'compromised'    => str_contains($validationError, 'data breach'),
                'integration_id' => $hibpMeta['id'],
            ], 422);
        }

        $credError = $this->verifyChangeCredentials($request, $effectiveModule, $id, $context, $dto);
        if ($credError !== null) {
            return $credError;
        }

        return $this->performDatabasePasswordUpdate($effectiveModule, $id, $dto->newPassword, $context);
    }

    private function verifyChangeCredentials(
        ServerRequestInterface $request,
        string $effectiveModule,
        int $id,
        PermissionContext $context,
        ChangeRecordPasswordDto $dto
    ): ?ResponseInterface {
        if ($this->passwordRepository === null) {
            return $this->jsonResponse(['error' => 'Database connection unavailable.'], 500);
        }
        $actorId = max(0, $context->actorUserId);
        $identifier = 'actor:' . $actorId;
        if ($actorId > 0 && $this->lockoutManager?->checkActiveLockout($identifier, $actorId) !== null) {
            return $this->jsonResponse([
                'error' => 'Account is temporarily locked due to multiple failed password attempts.',
            ], 423);
        }
        $isSelf = $this->authPolicy->isSelfTarget($effectiveModule, $id, $context);
        $verified = $isSelf
            ? ($dto->currentPassword !== ''
                && $this->passwordRepository->verifyCurrentPassword($effectiveModule, $id, $dto->currentPassword))
            : $this->authPolicy->verifyOperatorCredentials($context, $dto->currentPassword, $dto->mfaCode);
        $shouldRecordFailure = $isSelf
            || $this->session === null
            || !$this->reAuthService instanceof ReAuthenticationService;
        if (!$verified && $shouldRecordFailure && $actorId > 0 && $dto->currentPassword !== '') {
            $ip = \App\Core\Security\Http\ClientIpResolver::fromEnvironment()->resolve($request);
            $this->lockoutManager?->logAndEvaluateFailedPasswordCheck(
                $identifier, $ip, $request->getHeaderLine('User-Agent'), $actorId, $context->actorTierId
            );
        }

        $errorMessage = $isSelf
            ? 'Current password is required and must be valid.'
            : 'Step-up re-authentication or valid operator current password is required.';

        return $verified ? null : $this->jsonResponse(['error' => $errorMessage], 403);
    }

    /** Checks candidate password for known data breaches via Have I Been Pwned integration. */
    public function actionCheckPassword(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context
    ): ResponseInterface {
        $resolved = $this->resolveAuthorizedTargetModule($request, $module, $id, $context, false);
        if ($resolved instanceof ResponseInterface) {
            return $resolved;
        }

        $valResult = $this->validationService->validateRequest($request, ChangeRecordPasswordDto::class);
        /** @var ChangeRecordPasswordDto $dto */
        $dto = $valResult->dto ?? new ChangeRecordPasswordDto();
        $password = $dto->password !== '' ? $dto->password : $dto->newPassword;

        if (mb_strlen($password, 'UTF-8') < self::MIN_PASSWORD_LENGTH) {
            return $this->jsonResponse([
                'valid'       => false,
                'compromised' => false,
                'error'       => sprintf(
                    'Password must be at least %d characters long according to security standards.',
                    self::MIN_PASSWORD_LENGTH
                ),
            ], 422);
        }

        $isCompromised = $this->compromisedValidator->isCompromised($password);

        return $this->jsonResponse([
            'valid'       => !$isCompromised,
            'compromised' => $isCompromised,
            'integration' => $this->resolveHibpIntegrationMetadata(),
            'message'     => $isCompromised
                ? 'The chosen password has appeared in a data breach. ' .
                  'In accordance with OWASP ASVS and NIST SP 800-63B, please choose a different password.'
                : 'Password is secure and has not been detected in known data breaches (Have I Been Pwned).',
        ], 200);
    }

    private function resolveAuthorizedTargetModule(
        ServerRequestInterface $request,
        string $module,
        int $id,
        PermissionContext $context,
        bool $isMutation
    ): string|ResponseInterface {
        try {
            $effectiveModule = $this->authPolicy->resolveEffectiveTargetModule($request, $module, $context);
        } catch (PermissionDeniedException $e) {
            return $this->jsonResponse(['error' => DatabaseErrorSanitizer::sanitizeMessage($e)], 403);
        }

        return $this->validateChangePreconditions($effectiveModule, $id, $context, $isMutation) ?? $effectiveModule;
    }

    private function validateChangePreconditions(
        string $module,
        int $id,
        PermissionContext $context,
        bool $isMutation
    ): ?ResponseInterface {
        $isSupported = in_array($module, RecordPasswordAuthorizationPolicy::SUPPORTED_MODULES, true);
        if ($context->actorUserId <= 0 || !$isSupported) {
            return $context->actorUserId <= 0
                ? $this->jsonResponse(['error' => 'Unauthorized'], 401)
                : $this->jsonResponse([
                    'error' => 'Password operations are only supported for administrators and users.',
                ], 400);
        }
        if ($id <= 0) {
            $authError = $this->authPolicy->checkAuthorization($module, 0, $context, null);
            return $authError !== null ? $this->jsonResponse(['error' => $authError], 403) : null;
        }

        $targetTier = $this->authPolicy->resolveTargetTier($module);
        $target = $this->targetInspector?->inspectTarget($targetTier, $id);
        $error = $this->authPolicy->checkAuthorization($module, $id, $context, $target)
            ?? ($isMutation ? $this->authPolicy->checkAccountMutationPolicy($targetTier, $id, $target) : null);

        return $error !== null ? $this->jsonResponse(['error' => $error], 403) : null;
    }

    private function validatePasswordPolicy(string $newPassword, string $confirmPassword): ?string
    {
        $length = mb_strlen($newPassword, 'UTF-8');

        return match (true) {
            $newPassword === '' || $confirmPassword === '' => 'All password fields are required.',
            $length < self::MIN_PASSWORD_LENGTH => sprintf(
                'Password must be at least %d characters long according to security standards.',
                self::MIN_PASSWORD_LENGTH
            ),
            $length > self::MAX_PASSWORD_LENGTH => sprintf(
                'Password cannot exceed %d characters.',
                self::MAX_PASSWORD_LENGTH
            ),
            $newPassword !== $confirmPassword => 'New password and confirmation do not match.',
            $this->compromisedValidator->isCompromised($newPassword)
                => 'The chosen password has appeared in a data breach. Please choose a different password.',
            default => null,
        };
    }

    /** @return array{id: int|null, name: string, url: string} */
    private function resolveHibpIntegrationMetadata(): array
    {
        return $this->targetInspector?->resolveHibpIntegrationMetadata() ?? [
            'id'   => null,
            'name' => 'Have I Been Pwned - Pwned Passwords',
            'url'  => '/automation/integrations',
        ];
    }

    private function performDatabasePasswordUpdate(
        string $module,
        int $id,
        string $newPassword,
        PermissionContext $context
    ): ResponseInterface {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hash = password_hash($newPassword, $algo);
        $isSelf = $this->authPolicy->isSelfTarget($module, $id, $context);
        $retainSessionToken = ($isSelf && $this->session !== null && $this->session->getId() !== '')
            ? $this->session->getId()
            : null;

        try {
            if (
                $this->passwordRepository === null
                || !$this->passwordRepository->updatePassword($module, $id, $hash, $retainSessionToken)
            ) {
                return $this->jsonResponse(['error' => 'Record not found.'], 404);
            }
            if ($isSelf && $this->session !== null) {
                $this->session->regenerateId();
                $this->session->set('password_fingerprint', hash('sha256', $hash));
            }
            $this->auditPasswordChange($module, $id, $context);

            return $this->jsonResponse(['success' => true, 'message' => 'Password updated successfully.'], 200);
        } catch (Exception $e) {
            return $this->jsonResponse(['error' => DatabaseErrorSanitizer::sanitizeServerException($e)], 500);
        }
    }

    private function auditPasswordChange(string $module, int $id, PermissionContext $context): void
    {
        if ($this->auditRepo !== null) {
            try {
                $this->auditRepo->logUpdate(
                    $module,
                    $id,
                    ['password_hash' => ['old' => '(previous)', 'new' => '(updated)']],
                    $context
                );
                return;
            } catch (Exception $e) {
                error_log('Audit repository logging failed: ' . $e->getMessage());
            }
        }

        $this->passwordRepository?->logPasswordAudit($module, $id, $context);
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status): ResponseInterface
    {
        $isSuccess = isset($payload['success']) ? (bool) $payload['success'] : ($status >= 200 && $status < 300);
        $envelope = array_merge([
            'success' => $isSuccess,
            'status'  => $isSuccess,
            'data'    => $payload['data'] ?? ($isSuccess ? $payload : []),
        ], $payload);
        $envelope['success'] = $isSuccess;

        return $this->buildJsonResponse($this->factory, $envelope, $status);
    }
}
