<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Session\Application\Service\SessionLifetimePolicyResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Handles passive session status probes (`GET /api/v1/auth/session-status`) and explicit
 * interactive session keepalive extensions (`POST /api/v1/auth/session-keepalive`) per OWASP ASVS 5.0 V7.3.1.
 */
final readonly class AuthSessionStatusDelegate
{
    use ApiResponseTrait;

    private const string HEADER_CACHE_CONTROL = 'Cache-Control';
    private const string CACHE_NO_STORE = 'no-store, no-cache, must-revalidate';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private AuthUserContextResolver $userContextResolver,
        private ?SessionInterface $session = null,
        private ?PDO $pdo = null,
    ) {
    }

    public function status(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->resolveAuthenticatedActorId($request) <= 0) {
            return $this->jsonError($this->responseFactory, 'Unauthenticated', 401)
                ->withHeader(self::HEADER_CACHE_CONTROL, self::CACHE_NO_STORE);
        }

        $now = time();
        $tier = $this->userContextResolver->resolveTier($request);
        [$idleTimeout, $warningLead] = $this->resolvePolicyBounds($tier);
        $lastActivity = $this->resolveLastActivity($now);
        $remaining = max(0, $idleTimeout - max(0, $now - $lastActivity));
        if ($remaining <= 0) {
            return $this->jsonError($this->responseFactory, 'Session expired due to inactivity.', 401)
                ->withHeader(self::HEADER_CACHE_CONTROL, self::CACHE_NO_STORE);
        }

        return $this->buildEnvelopeResponse(
            $this->buildStatusData($idleTimeout, $warningLead, $lastActivity, $remaining, $now)
        );
    }

    public function keepalive(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->resolveAuthenticatedActorId($request) <= 0) {
            return $this->jsonError($this->responseFactory, 'Unauthenticated', 401)
                ->withHeader(self::HEADER_CACHE_CONTROL, self::CACHE_NO_STORE);
        }

        $now = time();
        $this->session?->set('last_activity', $now);
        $tier = $this->userContextResolver->resolveTier($request);
        [$idleTimeout, $warningLead] = $this->resolvePolicyBounds($tier);

        return $this->buildEnvelopeResponse(
            $this->buildStatusData($idleTimeout, $warningLead, $now, $idleTimeout, $now)
        );
    }

    private function resolveAuthenticatedActorId(ServerRequestInterface $request): int
    {
        $userAttr = $request->getAttribute('user');
        if (is_array($userAttr) && !empty($userAttr['id']) && is_numeric($userAttr['id'])) {
            return (int) $userAttr['id'];
        }
        $attrId = $request->getAttribute('user_id') ?? $request->getAttribute('actor_user_id');
        if (is_numeric($attrId) && (int) $attrId > 0) {
            return (int) $attrId;
        }
        $sessUid = (int) ($this->session?->get('user_id') ?? 0);

        return $sessUid > 0 ? $sessUid : (int) ($this->session?->get('cms_customer_id') ?? 0);
    }

    private function resolveLastActivity(int $fallbackNow): int
    {
        $raw = $this->session?->get('last_activity');

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : $fallbackNow;
    }

    /** @return array{0: int, 1: int} */
    private function resolvePolicyBounds(AppTier $tier): array
    {
        $effectivePdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $prefix = $tier->prefix();
        $idle = SessionLifetimePolicyResolver::resolveIdleTimeout($effectivePdo, $prefix);
        $lead = SessionLifetimePolicyResolver::resolveWarningLeadSeconds($effectivePdo, $prefix, $idle);

        return [$idle, $lead];
    }

    /** @return array<string, int|bool> */
    private function buildStatusData(
        int $idleTimeout,
        int $warningLead,
        int $lastActivity,
        int $remaining,
        int $now
    ): array {
        return [
            'authenticated'        => true,
            'idle_timeout_seconds' => $idleTimeout,
            'warning_lead_seconds' => $warningLead,
            'last_activity'        => $lastActivity,
            'expires_at'           => $lastActivity + $idleTimeout,
            'remaining_seconds'    => $remaining,
            'server_time'          => $now,
        ];
    }

    /** @param array<string, int|bool> $data */
    private function buildEnvelopeResponse(array $data): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, [
            'status'  => true,
            'success' => true,
            'data'    => $data,
        ], 200)->withHeader(self::HEADER_CACHE_CONTROL, self::CACHE_NO_STORE);
    }
}
