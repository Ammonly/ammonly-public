<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Evaluates declarative Profile MFA (`mfa_create` on `view_templates`) and `SudoModeMiddleware`
 * 300-second interactive MFA session step-up freshness for template package imports.
 *
 * @package App\Core\Template\Application\Security
 */
final readonly class TemplateImportMfaPolicyChecker
{
    private const string TARGET_MODULE = 'view_templates';
    private const string TARGET_OPERATION = 'create';

    public function __construct(
        private ProfileMfaPermissionRepositoryInterface $profileMfaRepo,
        private ?SudoModeMiddleware $sudoMiddleware = null,
    ) {
    }

    /**
     * Resolves a policy checker from an existing checker instance or a `ProfileMfaPermissionRepositoryInterface`.
     *
     * @param self|ProfileMfaPermissionRepositoryInterface|object|null $source
     */
    public static function fromSource(?object $source, ?SudoModeMiddleware $sudoMiddleware = null): ?self
    {
        if ($source instanceof self) {
            return ($source->sudoMiddleware === null && $sudoMiddleware !== null)
                ? new self($source->profileMfaRepo, $sudoMiddleware)
                : $source;
        }

        return $source instanceof ProfileMfaPermissionRepositoryInterface
            ? new self($source, $sudoMiddleware)
            : null;
    }

    public function isReady(): bool
    {
        return $this->sudoMiddleware !== null;
    }

    /**
     * Evaluates session step-up MFA freshness when the actor's profile requires MFA for `view_templates:create`.
     * Returns `null` when permitted, or a `403` MFA step-up decision response when blocked.
     */
    public function verifySessionStepUp(ServerRequestInterface $request, int $profileId): ?ResponseInterface
    {
        if (
            $this->sudoMiddleware === null
            || !$this->profileMfaRepo->requiresMfaForModuleOperation(
                $profileId,
                self::TARGET_MODULE,
                self::TARGET_OPERATION
            )
        ) {
            return null;
        }

        $session = $this->sudoMiddleware->resolveRequestSession($request);
        $userId = $this->sudoMiddleware->resolveRequestUserId($request);
        $reAuth = $this->sudoMiddleware->getReAuthService();

        return ($session === null || $userId === null || !$reAuth instanceof ReAuthenticationService)
            ? $this->sudoMiddleware->buildMfaDecisionResponse($request, false)
            : $this->evaluateSessionMfaFreshness($request, $this->sudoMiddleware, $reAuth, $session, $userId);
    }

    private function evaluateSessionMfaFreshness(
        ServerRequestInterface $request,
        SudoModeMiddleware $sudoMiddleware,
        ReAuthenticationService $reAuth,
        SessionInterface $session,
        int $userId,
    ): ?ResponseInterface {
        $enrolled = $reAuth->hasActiveMfaForUser($userId);
        $fresh = $enrolled && $reAuth->hasFreshMfa($session, HighRiskAdminSudoGate::MFA_STEP_UP_WINDOW_SECONDS);

        return $fresh ? null : $sudoMiddleware->buildMfaDecisionResponse($request, $enrolled);
    }
}
