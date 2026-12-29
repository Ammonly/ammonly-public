<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\Support\PermissionContextIdentityHydrator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SessionStepUpState;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Middleware\ScopeResolverMiddleware;
use App\Core\Security\StepUp\Policy\HighRiskAdminSudoGate;
use App\Core\Security\StepUp\Policy\ProfileMfaStepUpEnforcer;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserMfaDeviceRepository;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Creates a PermissionContext value object from the current Yii3 session and PSR-7 request.
 */
final readonly class PermissionContextFactory implements ResettableCacheInterface
{
    private PermissionContextIdentityHydrator $hydrator;

    public static function clearCache(): void
    {
        PermissionContextIdentityHydrator::clearCache();
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    public function __construct(
        private ?SessionInterface $session = null,
        private ?\PDO $pdo = null,
        private string $appProfile = 'admin',
        private ?ClientIpResolver $ipResolver = null,
        ?PermissionContextIdentityHydrator $hydrator = null,
    ) {
        $this->hydrator = $hydrator ?? new PermissionContextIdentityHydrator();
    }

    public function isSessionMfaEnrollmentRequired(): bool
    {
        return $this->session !== null && (bool) ($this->session->get('mfa_enrollment_required') ?? false);
    }

    /** Creates a PermissionContext from the current session and PSR-7 request. */
    public function createFromRequest(
        ServerRequestInterface $request, ?ModuleMetadata $module = null
    ): PermissionContext {
        $ipAddress = ($this->ipResolver ?? ClientIpResolver::fromEnvironment())->resolve($request);
        $activeScope = $this->resolveEffectiveProfile($request);
        $tier = AppTier::tryFromProfile($activeScope) ?? AppTier::controlPlane();
        $attrTierId = $request->getAttribute('actor_tier_id');
        $actorTierId = is_int($attrTierId) && AppTier::tryFromTierId($attrTierId) !== null
            ? $attrTierId
            : $tier->tierId();

        $sessionUser = $this->resolveSessionUser($request, $tier);
        $impersonatorUser = $this->resolveImpersonatorUser($request);
        $requestId = $this->resolveRequestId($request);

        if (!is_array($sessionUser) || empty($sessionUser['id'])) {
            return PermissionContext::anonymous($ipAddress, $requestId, $actorTierId);
        }

        $userId = (int) $sessionUser['id'];
        $isCrossTier = $actorTierId !== $tier->tierId();
        $isCrossTierSigned = $isCrossTier
            && ($request->getAttribute('tier_signature_verified') === true
                || $request->getAttribute('internal_subrequest') === true);
        $structIds = $isCrossTierSigned
            ? $this->resolveSessionOnlyIdentity($sessionUser, true)
            : $this->hydrateAuthoritativeIdentity($sessionUser, $tier, $userId, $isCrossTier);
        if ($structIds === null) {
            return PermissionContext::anonymous($ipAddress, $requestId, $actorTierId);
        }

        return PermissionContext::fromSession(
            $sessionUser, $ipAddress, $module !== null && $module->hasOwnerScope(),
            $requestId, $structIds, $impersonatorUser, $actorTierId
        )->withStepUpState($this->resolveSessionStepUpState($request, $tier, $actorTierId));
    }

    private function resolveSessionStepUpState(
        ServerRequestInterface $request, AppTier $tier, int $actorTierId
    ): ?SessionStepUpState {
        if (!ProfileMfaStepUpEnforcer::isInteractiveSessionRequest($request)) {
            return null;
        }
        $attrSession = $request->getAttribute('session');
        $session = $this->session ?? ($attrSession instanceof SessionInterface ? $attrSession : null);
        $hasSessionBackedAuth = $request->getAttribute('auth_type') === 'session'
            || ($session !== null && ($session->has('user') || $session->has('user_id')));
        if (!$hasSessionBackedAuth) {
            return null;
        }

        $mfaTs = $session !== null
            ? (int) ($session->get(ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY) ?? 0)
            : 0;
        $hasFreshMfa = $mfaTs > 0 && (time() - $mfaTs) <= HighRiskAdminSudoGate::MFA_STEP_UP_WINDOW_SECONDS;
        $pdo = $this->pdo;
        $actorPrefix = (AppTier::tryFromTierId($actorTierId) ?? $tier)->prefix();

        return new SessionStepUpState(
            isInteractiveSession: true,
            hasFreshMfa: $hasFreshMfa,
            hasEnrolledMfa: null,
            enrollmentResolver: static function (int $uid) use ($pdo, $actorPrefix): bool {
                if ($pdo === null || $uid <= 0) {
                    return false;
                }
                try {
                    return (new SqlUserMfaDeviceRepository($pdo, $actorPrefix))->hasAnyActiveMfaFactor($uid);
                } catch (\PDOException $e) {
                    error_log('[PermissionContextFactory] MFA factor lookup failed closed: ' . $e->getMessage());
                    return false;
                }
            },
            enabledResolver: static fn(): bool => HighRiskAdminSudoGate::isOperationStepUpEnabled($pdo, $actorPrefix),
        );
    }

    /** Resolves the effective application profile from request scope attribute. */
    private function resolveEffectiveProfile(ServerRequestInterface $request): string
    {
        $tierProfile = $this->resolveTierAttributeProfile($request);
        if ($tierProfile !== null) {
            return $tierProfile;
        }

        $scope = $request->getAttribute(ScopeResolverMiddleware::REQUEST_ATTRIBUTE);
        if (is_string($scope) && $scope !== '' && $scope !== 'admin') {
            return $scope;
        }

        return $this->resolveFallbackProfile(is_string($scope) ? $scope : '');
    }

    private function resolveTierAttributeProfile(ServerRequestInterface $request): ?string
    {
        $reqTier = $request->getAttribute('request_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('app_tier');
        if ($reqTier instanceof AppTier) {
            return $reqTier->value;
        }
        if (is_string($reqTier) && trim($reqTier) !== '' && AppTier::tryFromProfile($reqTier) !== null) {
            return strtolower(trim($reqTier));
        }

        $trimmedBase = trim((string) $request->getAttribute('base_path', ''), '/');

        return ($trimmedBase !== '' && AppTier::tryFromProfile($trimmedBase) !== null)
            ? strtolower($trimmedBase)
            : null;
    }

    private function resolveFallbackProfile(string $scope): string
    {
        if ($this->appProfile !== '' && $this->appProfile !== 'admin') {
            return $this->appProfile;
        }

        $constProfile = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        if ($constProfile !== '') {
            return $constProfile;
        }

        return $scope !== '' ? $scope : $this->appProfile;
    }

    /** @param array<string, mixed> $sessionUser @return list<int>|null */
    private function hydrateAuthoritativeIdentity(
        array &$sessionUser, AppTier $tier, int $userId, bool $isCrossTier = false
    ): ?array {
        if ($this->pdo === null || $userId <= 0) {
            return $this->resolveSessionOnlyIdentity($sessionUser, $isCrossTier);
        }

        $dbData = $this->hydrator->loadUserIdentity($this->pdo, $tier, $userId);
        if (
            ($dbData['user_missing'] ?? false) === true
            || (isset($dbData['special_access']) && (int) $dbData['special_access'] !== 1)
        ) {
            return null;
        }
        if (($dbData['query_failed'] ?? false) === true) {
            $sessionUser['is_superuser'] = false;
            $sessionUser['profile_id'] = 0;
            $sessionUser['access_id'] = 0;
            $structIds = [];
        } else {
            $hasChanges = $this->applyAuthoritativeDbFields($sessionUser, $dbData);
            if ((bool) ($sessionUser['is_superuser'] ?? false)) {
                $sessionUser['profile_id'] = null;
                $sessionUser['access_id'] = 1;
                $structIds = [];
            } else {
                $structIds = $this->hydrator->loadUserStructureIds($this->pdo, $tier, $userId);
                if (($sessionUser['structure_ids'] ?? null) !== $structIds) {
                    $sessionUser['structure_ids'] = $structIds;
                    $hasChanges = true;
                }
            }
            if ($hasChanges) {
                $this->persistSessionUser($sessionUser);
            }
        }

        return $structIds;
    }

    /** @param array<string, mixed> $sessionUser @return list<int> */
    private function resolveSessionOnlyIdentity(array &$sessionUser, bool $zeroForeignSurrogates = false): array
    {
        if ((bool) ($sessionUser['is_superuser'] ?? false)) {
            $sessionUser['profile_id'] = null;
            $sessionUser['access_id'] = 1;
            return [];
        }
        if ($zeroForeignSurrogates) {
            $sessionUser['profile_id'] = 0;
            $sessionUser['access_id'] = 0;
            $sessionUser['structure_ids'] = [];
            unset($sessionUser['structure_id'], $sessionUser['company_id'], $sessionUser['parent_id']);
            return [];
        }

        return isset($sessionUser['structure_ids']) && is_array($sessionUser['structure_ids'])
            ? array_values(array_map('intval', $sessionUser['structure_ids']))
            : [];
    }

    /**
     * @param array<string, mixed>                $sessionUser
     * @param array<string, int|bool|string|null> $dbData
     */
    private function applyAuthoritativeDbFields(array &$sessionUser, array $dbData): bool
    {
        $changed = false;
        if (
            array_key_exists('is_superuser', $dbData)
            && (bool) ($sessionUser['is_superuser'] ?? false) !== $dbData['is_superuser']
        ) {
            $sessionUser['is_superuser'] = $dbData['is_superuser'];
            $changed = true;
        }
        foreach (['profile_id', 'access_id', 'company_id', 'parent_id', 'email', 'status'] as $key) {
            if (!array_key_exists($key, $dbData)) {
                continue;
            }
            $value = $key === 'email' && is_string($dbData[$key])
                ? strtolower(trim($dbData[$key]))
                : $dbData[$key];
            if ($this->shouldApplyDbFieldValue($sessionUser, $dbData, $key, $value)) {
                $sessionUser[$key] = $value;
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed>                $sessionUser
     * @param array<string, int|bool|string|null> $dbData
     */
    private function shouldApplyDbFieldValue(array $sessionUser, array $dbData, string $key, mixed $value): bool
    {
        $isIdentityRoleKey = in_array($key, ['profile_id', 'access_id'], true);
        $shouldOverwrite = ($dbData['found'] ?? false) === true
            || ($isIdentityRoleKey && empty($sessionUser[$key]));

        return $shouldOverwrite && ($sessionUser[$key] ?? null) !== $value;
    }

    /** @param array<string, mixed> $sessionUser */
    private function persistSessionUser(array $sessionUser): void
    {
        if ($this->session !== null && $this->session->has('user')) {
            $this->session->set('user', $sessionUser);
        }
    }

    /** @return array<string, mixed>|null */
    private function resolveSessionUser(ServerRequestInterface $request, AppTier $tier): ?array
    {
        $requestUser = $request->getAttribute('user');
        if (is_array($requestUser) && !empty($requestUser['id'])) {
            return $requestUser;
        }

        return $this->resolveFrameworkSessionUser($tier);
    }

    /** @return array<string, mixed>|null */
    private function resolveImpersonatorUser(ServerRequestInterface $request): ?array
    {
        $requestImpersonator = $request->getAttribute('impersonator_user');
        if (is_array($requestImpersonator) && !empty($requestImpersonator['id'])) {
            return $requestImpersonator;
        }

        $sessionImp = ($this->session !== null && $this->session->has('impersonator_user'))
            ? $this->session->get('impersonator_user')
            : null;

        return is_array($sessionImp) ? $sessionImp : null;
    }

    /** @return array<string, mixed>|null */
    private function resolveFrameworkSessionUser(AppTier $tier): ?array
    {
        if ($this->session === null) {
            return null;
        }

        $resolved = null;
        if ($this->session->has('user')) {
            $resolved = $this->session->get('user');
        } elseif ($this->session->has('user_id')) {
            $resolved = [
                'id'           => (int) $this->session->get('user_id'),
                'is_superuser' => (bool) $this->session->get('is_superuser', false),
            ];
        } elseif ($tier->hasCapability('cms')) {
            $resolved = $this->resolveCmsCustomerSessionUser($tier);
        }

        return is_array($resolved) ? $resolved : null;
    }

    /** @return array<string, mixed>|null */
    private function resolveCmsCustomerSessionUser(AppTier $tier): ?array
    {
        if ($this->session === null) {
            return null;
        }
        $cust = $this->session->has('cms_customer') ? $this->session->get('cms_customer') : null;
        $fallbackId = $this->session->has('cms_customer_id') ? (int) $this->session->get('cms_customer_id') : 0;
        $custId = match (true) {
            is_array($cust) && !empty($cust['id']) => (int) $cust['id'],
            is_object($cust) && isset($cust->id) && is_numeric($cust->id) => (int) $cust->id,
            default => $fallbackId,
        };
        if ($custId <= 0) {
            return null;
        }

        $email = match (true) {
            is_array($cust) => (string) ($cust['email'] ?? ''),
            is_object($cust) && isset($cust->email) => (string) $cust->email,
            default => (string) $this->session->get('cms_customer_email', ''),
        };
        $username = match (true) {
            is_array($cust) => (string) ($cust['name'] ?? $cust['email'] ?? ''),
            is_object($cust) && isset($cust->username) => (string) $cust->username,
            default => (string) $this->session->get('cms_customer_name', ''),
        };

        $rawProf = is_array($cust) ? ($cust['profile_id'] ?? 0) : ($cust->profileId ?? 0);
        $rawAcc = is_array($cust) ? ($cust['access_id'] ?? 0) : ($cust->accessId ?? 0);
        $profileId = is_numeric($rawProf) && (int) $rawProf > 0 ? (int) $rawProf : 0;
        $accessId = is_numeric($rawAcc) && (int) $rawAcc > 0 ? (int) $rawAcc : 0;

        return [
            'id' => $custId, 'email' => $email, 'username' => $username, 'is_superuser' => false,
            'profile_id' => $profileId, 'access_id' => $accessId, 'tier_id' => $tier->tierId(),
        ];
    }

    private function resolveRequestId(ServerRequestInterface $request): ?string
    {
        $header = $request->getHeaderLine('X-Request-ID');
        if ($header !== '') {
            return $header;
        }

        $attr = $request->getAttribute('request_id');

        return is_string($attr) && $attr !== '' ? $attr : null;
    }
}
